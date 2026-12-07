<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProductVariant;
use App\Models\ShopFeeConfig;
use App\Services\Analytics\PricingRecommenderService;
use App\Services\Shopee\ActiveShopResolver;
use App\Support\CollectionPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class PricingCalculatorController extends Controller
{
    public function __construct(
        private readonly ActiveShopResolver $shopResolver,
        private readonly PricingRecommenderService $recommender,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $shop = $this->shopResolver->resolve();
        $search = trim((string) $request->query('search', ''));
        $statusFilter = strtoupper(trim((string) $request->query('status', 'ALL')));
        if (! in_array($statusFilter, ['ALL', 'NORMAL', 'UNLIST'], true)) {
            $statusFilter = 'ALL';
        }
        $perPage = (int) $request->query('per_page', 10);
        $page = (int) $request->query('page', 1);

        $allVariants = ProductVariant::query()
            ->with('product:id,item_name,shopee_shop_id,status')
            ->whereHas('product', fn ($q) => $q->where('shopee_shop_id', $shop->id))
            ->orderBy('sku')
            ->get();

        $statusCountsRaw = $allVariants
            ->groupBy(fn (ProductVariant $v) => (string) ($v->product?->status ?? 'NORMAL'))
            ->map->count();

        $filteredHppRows = $allVariants
            ->when($statusFilter !== '' && $statusFilter !== 'ALL', fn ($c) => $c->filter(fn (ProductVariant $v) => ($v->product?->status ?? 'NORMAL') === $statusFilter))
            ->when($search !== '', fn ($c) => $c->filter(fn (ProductVariant $v) => stripos(($v->product?->item_name ?? '').' '.$v->sku.' '.$v->variant_name, $search) !== false))
            ->map(fn (ProductVariant $v) => [
                'id' => $v->id,
                'product_id' => $v->product_id,
                'sku' => $v->sku,
                'variant_name' => $v->variant_name,
                'original_price' => (float) $v->original_price,
                'current_price' => (float) $v->current_price,
                'stock' => (int) $v->stock,
                'hpp_amount' => (float) $v->hpp_amount,
                'packaging_cost' => (float) $v->packaging_cost,
                'unit_hpp' => $v->totalUnitHpp(),
                'trapped_capital' => $v->trappedCapital(),
                'target_margin_percent' => (float) $v->target_margin_percent,
                'shopee_fee_schema' => $v->shopee_fee_schema,
                'product' => $v->product ? [
                    'id' => $v->product->id,
                    'item_name' => $v->product->item_name,
                    'status' => $v->product->status,
                ] : null,
            ])
            ->values();

        return response()->json([
            'fee_configs' => ShopFeeConfig::query()
                ->where('shopee_shop_id', $shop->id)
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->get(),
            'variants' => $allVariants,
            'hpp_table' => CollectionPaginator::paginate($filteredHppRows, $perPage, $page),
            'status_counts' => [
                'ALL' => $allVariants->count(),
                'NORMAL' => (int) ($statusCountsRaw['NORMAL'] ?? 0),
                'UNLIST' => (int) ($statusCountsRaw['UNLIST'] ?? 0),
            ],
            'low_stock_threshold' => ProductVariant::LOW_STOCK_THRESHOLD,
        ]);
    }

    public function calculate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'hpp_amount' => ['required', 'numeric', 'min:0'],
            'packaging_cost' => ['required', 'numeric', 'min:0'],
            'variant_id' => ['nullable', 'exists:product_variants,id'],
            'fee_config_id' => ['nullable', 'exists:shop_fee_configs,id'],
            'target_margin_percent' => ['required', 'numeric', 'min:0', 'max:90'],
        ]);

        $shop = $this->shopResolver->resolve();

        if (! empty($validated['variant_id'])) {
            $variant = ProductVariant::query()
                ->whereHas('product', fn ($q) => $q->where('shopee_shop_id', $shop->id))
                ->findOrFail($validated['variant_id']);
            $feeConfig = $variant->resolveShopeeFeeConfig();
        } else {
            $feeConfig = ! empty($validated['fee_config_id'])
                ? ShopFeeConfig::query()->findOrFail($validated['fee_config_id'])
                : ShopFeeConfig::query()->where('shopee_shop_id', $shop->id)->where('is_active', true)->orderByDesc('is_default')->firstOrFail();
        }

        try {
            $recommendation = $this->recommender->recommend(
                (float) $validated['hpp_amount'],
                (float) $validated['packaging_cost'],
                $feeConfig,
                (float) $validated['target_margin_percent'],
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (isset($variant)) {
            $variant->update([
                'target_margin_percent' => round((float) $validated['target_margin_percent'], 4),
            ]);
        }

        return response()->json([
            'fee_config' => $feeConfig,
            'recommendation' => $recommendation,
        ]);
    }
}
