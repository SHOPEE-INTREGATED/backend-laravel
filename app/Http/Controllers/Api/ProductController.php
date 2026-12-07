<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HppHistory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShopFeeConfig;
use App\Services\Analytics\SalesAnalyticsService;
use App\Services\Shopee\ActiveShopResolver;
use App\Services\Shopee\ShopeeClient;
use App\Services\Shopee\ShopeeSyncService;
use App\Support\CollectionPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ProductController extends Controller
{
    public function __construct(
        private readonly ActiveShopResolver $shopResolver,
        private readonly ShopeeClient $shopeeClient,
        private readonly ShopeeSyncService $syncService,
        private readonly SalesAnalyticsService $analytics,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $shop = $this->shopResolver->resolve();
        $range = $this->analytics->resolveDateRange($request, 30, 365);
        $sort = $request->query('sort') === 'desc' ? 'desc' : 'asc';
        $search = trim((string) $request->query('search', ''));
        $statusFilter = strtoupper(trim((string) $request->query('status', 'ALL')));
        if (! in_array($statusFilter, ['ALL', 'NORMAL', 'UNLIST'], true)) {
            $statusFilter = 'ALL';
        }
        $stockStatus = strtoupper(trim((string) $request->query('stock_status', 'ALL')));

        if (! in_array($stockStatus, ['ALL', 'LOW_STOCK', 'OUT_OF_STOCK', 'AVAILABLE'], true)) {
            $stockStatus = 'ALL';
        }

        $allRanking = collect($this->analytics->productRanking($shop, $range['from'], $range['to'], $sort));

        $statusCountsRaw = $allRanking
            ->groupBy(fn (array $row): string => (string) ($row['product_status'] ?? 'NORMAL'))
            ->map->count();

        $statusScopedRanking = $allRanking
            ->when($statusFilter !== '' && $statusFilter !== 'ALL', fn ($c) => $c->filter(
                fn (array $row): bool => ($row['product_status'] ?? 'NORMAL') === $statusFilter
            ));

        $stockCounts = [
            'ALL' => $statusScopedRanking->count(),
            'LOW_STOCK' => $statusScopedRanking->filter(fn (array $row): bool => $this->matchesStockStatus((int) $row['stock'], 'LOW_STOCK'))->count(),
            'OUT_OF_STOCK' => $statusScopedRanking->filter(fn (array $row): bool => $this->matchesStockStatus((int) $row['stock'], 'OUT_OF_STOCK'))->count(),
            'AVAILABLE' => $statusScopedRanking->filter(fn (array $row): bool => $this->matchesStockStatus((int) $row['stock'], 'AVAILABLE'))->count(),
        ];

        $products = Product::query()
            ->with(['variants.hppHistories' => fn ($q) => $q->latest('created_at')->limit(5)])
            ->where('shopee_shop_id', $shop->id)
            ->when($statusFilter !== '' && $statusFilter !== 'ALL', fn ($q) => $q->where('status', $statusFilter))
            ->when($stockStatus !== 'ALL', fn ($q) => $q->whereHas('variants', function ($variantQuery) use ($stockStatus): void {
                match ($stockStatus) {
                    'LOW_STOCK' => $variantQuery->whereBetween('stock', [1, ProductVariant::LOW_STOCK_THRESHOLD]),
                    'OUT_OF_STOCK' => $variantQuery->where('stock', '<=', 0),
                    'AVAILABLE' => $variantQuery->where('stock', '>', ProductVariant::LOW_STOCK_THRESHOLD),
                    default => null,
                };
            }))
            ->when($search !== '', function ($q) use ($search): void {
                $pattern = '%'.mb_strtolower($search).'%';
                $q->where(function ($inner) use ($pattern): void {
                    $inner->whereRaw('LOWER(item_name) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(COALESCE(item_sku, \'\')) LIKE ?', [$pattern])
                        ->orWhereHas('variants', fn ($v) => $v->whereRaw('LOWER(COALESCE(sku, \'\')) LIKE ?', [$pattern]));
                });
            })
            ->orderBy('item_name')
            ->get();

        $ranking = $statusScopedRanking
            ->when($stockStatus !== 'ALL', fn ($c) => $c->filter(
                fn (array $row): bool => $this->matchesStockStatus((int) $row['stock'], $stockStatus)
            ))
            ->when($search !== '', fn ($c) => $c->filter(
                fn (array $row): bool => stripos($row['item_name'].' '.$row['sku'].' '.$row['variant_name'], $search) !== false
            ))
            ->values();

        $perPage = (int) $request->query('per_page', 10);
        $page = (int) $request->query('page', 1);

        return response()->json([
            'products' => $products,
            'ranking' => $ranking,
            'items' => CollectionPaginator::paginate($ranking, $perPage, $page),
            'status_counts' => [
                'ALL' => $allRanking->count(),
                'NORMAL' => (int) ($statusCountsRaw['NORMAL'] ?? 0),
                'UNLIST' => (int) ($statusCountsRaw['UNLIST'] ?? 0),
            ],
            'stock_counts' => $stockCounts,
            'low_stock_threshold' => ProductVariant::LOW_STOCK_THRESHOLD,
            'period_days' => $range['days'],
            'period' => [
                'from' => $range['from']->toDateString(),
                'to' => $range['to']->toDateString(),
                'days' => $range['days'],
                'is_custom' => $range['is_custom'],
            ],
            'sort' => $sort,
        ]);
    }

    public function updateHpp(Request $request, ProductVariant $variant): JsonResponse
    {
        $validated = $request->validate([
            'hpp_amount' => ['required', 'numeric', 'min:0'],
            'packaging_cost' => ['required', 'numeric', 'min:0'],
            'target_margin_percent' => ['sometimes', 'numeric', 'min:0', 'max:90'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $this->persistHppFields(
            $variant,
            (float) $validated['hpp_amount'],
            (float) $validated['packaging_cost'],
            isset($validated['target_margin_percent']) ? (float) $validated['target_margin_percent'] : null,
            $validated['note'] ?? 'Update HPP dari dashboard',
            $request->user()?->id,
        );

        return response()->json([
            'message' => 'HPP varian berhasil diperbarui.',
            'variant' => $variant->fresh('hppHistories'),
        ]);
    }

    public function updateStock(Request $request, ProductVariant $variant): JsonResponse
    {
        $validated = $request->validate([
            'stock' => ['required', 'integer', 'min:0'],
        ]);

        $variant->load('product.shopeeShop');
        $newStock = (int) $validated['stock'];

        $pushedToShopee = $this->pushShopeeVariantMutation(
            $variant,
            fn ($shop) => $this->shopeeClient->updateStock($shop, (int) $variant->product->shopee_item_id, [
                [
                    'model_id' => (int) $variant->shopee_model_id,
                    'seller_stock' => [['stock' => $newStock]],
                ],
            ]),
        );

        $variant->update(['stock' => $newStock]);

        return response()->json([
            'message' => $pushedToShopee
                ? 'Stok berhasil diperbarui ke Shopee dan database lokal.'
                : 'Stok lokal diperbarui (mode demo: hubungkan toko Shopee untuk sinkronisasi langsung).',
            'pushed_to_shopee' => $pushedToShopee,
            'variant' => $variant->fresh(),
        ]);
    }

    public function updatePrice(Request $request, ProductVariant $variant): JsonResponse
    {
        $validated = $request->validate([
            'original_price' => ['required', 'numeric', 'min:100'],
        ]);

        $variant->load('product.shopeeShop');

        $originalPrice = (float) $validated['original_price'];
        $pushedToShopee = $this->pushOriginalPriceToShopee($variant, $originalPrice);

        $variant->update([
            'original_price' => $originalPrice,
            'current_price' => $originalPrice,
        ]);

        return response()->json([
            'message' => $pushedToShopee
                ? 'Harga jual berhasil diperbarui ke Shopee dan database lokal.'
                : 'Harga lokal diperbarui (mode demo: hubungkan toko Shopee untuk sinkronisasi langsung).',
            'pushed_to_shopee' => $pushedToShopee,
            'variant' => $variant->fresh(),
        ]);
    }

    public function applyCalculatedPricing(Request $request, ProductVariant $variant): JsonResponse
    {
        $validated = $request->validate([
            'original_price' => ['required', 'numeric', 'min:100'],
            'hpp_amount' => ['required', 'numeric', 'min:0'],
            'packaging_cost' => ['required', 'numeric', 'min:0'],
            'target_margin_percent' => ['required', 'numeric', 'min:0', 'max:90'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $variant->load('product.shopeeShop');

        $originalPrice = (float) $validated['original_price'];
        $pushedToShopee = $this->pushOriginalPriceToShopee($variant, $originalPrice);

        DB::transaction(function () use ($request, $variant, $validated, $originalPrice): void {
            $variant->update([
                'original_price' => $originalPrice,
                'current_price' => $originalPrice,
            ]);

            $this->persistHppFields(
                $variant,
                (float) $validated['hpp_amount'],
                (float) $validated['packaging_cost'],
                (float) $validated['target_margin_percent'],
                $validated['note'] ?? 'Penyesuaian harga & HPP dari Kalkulator',
                $request->user()?->id,
            );
        });

        return response()->json([
            'message' => $pushedToShopee
                ? 'Harga jual, HPP, biaya packing, dan target profit berhasil disesuaikan ke Produk & HPP serta disinkronkan ke Shopee.'
                : 'Harga jual, HPP, biaya packing, dan target profit berhasil disesuaikan ke Produk & HPP lokal (mode demo: hubungkan toko Shopee untuk sinkronisasi langsung).',
            'pushed_to_shopee' => $pushedToShopee,
            'variant' => $variant->fresh(['product', 'hppHistories']),
        ]);
    }

    public function updateFeeSchema(Request $request, ProductVariant $variant): JsonResponse
    {
        $validated = $request->validate(ShopFeeConfig::schemaValidationRules());
        $normalized = ShopFeeConfig::buildNormalizedSchema($validated);

        $variant->update([
            'shopee_fee_schema' => $normalized,
        ]);

        return response()->json([
            'message' => 'Skema potongan Shopee untuk produk ini berhasil disimpan.',
            'variant' => $variant->fresh(['product']),
        ]);
    }

    public function sync(): JsonResponse
    {
        $shop = $this->shopResolver->resolve();
        $count = $this->syncService->syncProducts($shop);

        return response()->json([
            'message' => "Sinkronisasi {$count} produk (normal & diarsipkan) dari Shopee berhasil.",
            'synced_count' => $count,
        ]);
    }

    private function pushOriginalPriceToShopee(ProductVariant $variant, float $originalPrice): bool
    {
        return $this->pushShopeeVariantMutation(
            $variant,
            fn ($shop) => $this->shopeeClient->updatePrice($shop, (int) $variant->product->shopee_item_id, [
                [
                    'model_id' => (int) $variant->shopee_model_id,
                    'original_price' => $originalPrice,
                ],
            ]),
        );
    }

    /** Push a live Shopee mutation when connected, converting API rejections into HTTP 422 before mutating local DB. */
    private function pushShopeeVariantMutation(ProductVariant $variant, callable $operation): bool
    {
        $shop = $variant->product->shopeeShop;
        if ($shop->status !== 'connected') {
            return false;
        }

        try {
            $operation($shop);
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage(), $e);
        }

        return true;
    }

    private function matchesStockStatus(int $stock, string $stockStatus): bool
    {
        return match ($stockStatus) {
            'LOW_STOCK' => $stock >= 1 && $stock <= ProductVariant::LOW_STOCK_THRESHOLD,
            'OUT_OF_STOCK' => $stock <= 0,
            'AVAILABLE' => $stock > ProductVariant::LOW_STOCK_THRESHOLD,
            default => true,
        };
    }

    private function persistHppFields(
        ProductVariant $variant,
        float $hppAmount,
        float $packagingCost,
        ?float $targetMarginPercent,
        string $note,
        ?int $userId,
    ): void {
        $oldHpp = (float) $variant->hpp_amount;
        $oldPack = (float) $variant->packaging_cost;

        $variant->update([
            'hpp_amount' => $hppAmount,
            'packaging_cost' => $packagingCost,
            'target_margin_percent' => $targetMarginPercent ?? $variant->target_margin_percent,
        ]);

        if ($oldHpp !== $hppAmount || $oldPack !== $packagingCost) {
            HppHistory::query()->create([
                'product_variant_id' => $variant->id,
                'old_hpp' => $oldHpp,
                'new_hpp' => $hppAmount,
                'old_packaging_cost' => $oldPack,
                'new_packaging_cost' => $packagingCost,
                'note' => $note,
                'changed_by' => $userId,
                'created_at' => now(),
            ]);
        }
    }
}
