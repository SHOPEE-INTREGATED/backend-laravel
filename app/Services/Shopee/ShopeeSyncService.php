<?php

namespace App\Services\Shopee;

use App\Models\Order;
use App\Models\OrderFinancial;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShopeeShop;
use App\Models\ShopFeeConfig;
use App\Models\SyncLog;
use App\Services\Analytics\FeeDriftDetectorService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class ShopeeSyncService
{
    public function __construct(
        private readonly ShopeeClient $client,
        private readonly FeeDriftDetectorService $feeDriftDetector,
    ) {}

    public function syncShopProfile(ShopeeShop $shop): ShopeeShop
    {
        if ($shop->status !== 'connected' || ! $this->client->isConfigured()) {
            return $shop;
        }

        try {
            $info = $this->client->getShopInfo($shop);
            $nextName = trim((string) ($info['shop_name'] ?? ''));

            if ($nextName !== '' || ! empty($info)) {
                $shop->update([
                    'shop_name' => $nextName !== '' ? $nextName : $shop->shop_name,
                    'region' => $info['region'] ?? $shop->region ?? 'ID',
                    'raw_shop_info' => ! empty($info) ? $info : $shop->raw_shop_info,
                ]);
            }
        } catch (Throwable) {
            // Preserve existing shop metadata if Shopee get_shop_info transiently fails
        }

        try {
            $profile = $this->client->getShopProfile($shop);
            $updates = [];

            $profileName = trim((string) ($profile['shop_name'] ?? ''));
            if ($profileName !== '') {
                $updates['shop_name'] = $profileName;
            }

            if (is_array($profile) && array_key_exists('shop_logo', $profile)) {
                $updates['shopee_logo_url'] = $this->sanitizeShopeeLogoUrl($profile['shop_logo']);
            }

            if ($updates !== []) {
                $shop->update($updates);
            }
        } catch (Throwable) {
            // Preserve existing Shopee profile avatar if get_profile transiently fails
        }

        return $shop->fresh() ?? $shop;
    }

    private function sanitizeShopeeLogoUrl(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }

        $trimmed = trim($url);
        if ($trimmed === '' || strlen($trimmed) > 2048 || filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));

        return in_array($scheme, ['https', 'http'], true) ? $trimmed : null;
    }

    public function syncProducts(ShopeeShop $shop, bool $refreshProfile = true): int
    {
        $log = SyncLog::query()->create([
            'shopee_shop_id' => $shop->id,
            'sync_type' => 'products',
            'status' => 'running',
            'started_at' => now(),
        ]);

        try {
            $synced = 0;

            foreach (['NORMAL', 'UNLIST'] as $itemStatus) {
                $offset = 0;

                do {
                    $listRes = $this->client->getItemList($shop, $offset, 50, $itemStatus);
                    $items = $listRes['item'] ?? [];
                    $itemIds = collect($items)->pluck('item_id')->filter()->values()->all();

                    if (empty($itemIds)) {
                        break;
                    }

                    $baseInfos = collect($this->client->getItemBaseInfo($shop, $itemIds)['item_list'] ?? [])->keyBy('item_id');
                    $extraInfos = collect($this->client->getItemExtraInfo($shop, $itemIds)['item_list'] ?? [])->keyBy('item_id');

                    foreach ($itemIds as $itemId) {
                        $base = $baseInfos->get($itemId, []);
                        $extra = $extraInfos->get($itemId, []);

                        $product = Product::query()->updateOrCreate(
                            [
                                'shopee_shop_id' => $shop->id,
                                'shopee_item_id' => $itemId,
                            ],
                            [
                                'item_name' => $base['item_name'] ?? 'Produk #'.$itemId,
                                'item_sku' => $base['item_sku'] ?? null,
                                'category_id' => $base['category_id'] ?? null,
                                'image_url' => $base['image']['image_url_list'][0] ?? null,
                                'status' => $base['item_status'] ?? $itemStatus,
                                'has_model' => (bool) ($base['has_model'] ?? false),
                                'total_sold_shopee' => (int) ($extra['sale'] ?? 0),
                                'views' => (int) ($extra['views'] ?? 0),
                                'likes' => (int) ($extra['likes'] ?? 0),
                                'rating_star' => isset($extra['rating_star']) ? (float) $extra['rating_star'] : null,
                                'last_synced_at' => now(),
                                'raw_payload' => $base,
                            ]
                        );

                        $this->syncProductVariants($shop, $product, $base);
                        $synced++;
                    }

                    $hasNext = (bool) ($listRes['has_next_page'] ?? false);
                    $offset = (int) ($listRes['next_offset'] ?? ($offset + 50));
                } while ($hasNext);
            }

            if ($refreshProfile) {
                $this->syncShopProfile($shop);
            }
            $shop->update(['last_synced_at' => now()]);
            $log->update(['status' => 'success', 'records_synced' => $synced, 'finished_at' => now()]);

            return $synced;
        } catch (Throwable $e) {
            $log->update(['status' => 'failed', 'error_message' => $e->getMessage(), 'finished_at' => now()]);
            throw $e;
        }
    }

    public function syncOrders(ShopeeShop $shop, Carbon $from, Carbon $to): int
    {
        $log = SyncLog::query()->create([
            'shopee_shop_id' => $shop->id,
            'sync_type' => 'orders',
            'status' => 'running',
            'started_at' => now(),
        ]);

        try {
            $synced = 0;
            $chunkEnd = $to->copy();

            // Shopee get_order_list allows max 15 days per request
            while ($chunkEnd->gt($from)) {
                $chunkStart = $chunkEnd->copy()->subDays(14);
                if ($chunkStart->lt($from)) {
                    $chunkStart = $from->copy();
                }

                $cursor = '';
                do {
                    $listRes = $this->client->getOrderList(
                        $shop,
                        $chunkStart->timestamp,
                        $chunkEnd->timestamp,
                        $cursor,
                        50,
                        'update_time',
                    );

                    $orderSns = collect($listRes['order_list'] ?? [])->pluck('order_sn')->filter()->values()->all();
                    foreach (array_chunk($orderSns, 50) as $batch) {
                        $detailRes = $this->client->getOrderDetail($shop, $batch);
                        foreach ($detailRes['order_list'] ?? [] as $orderData) {
                            $order = $this->upsertOrderFromDetail($shop, $orderData);
                            if ($order->order_status === 'COMPLETED' && ! $order->escrow_synced_at) {
                                $this->syncEscrowForOrder($shop, $order);
                            }
                            $synced++;
                        }
                    }

                    $more = (bool) ($listRes['more'] ?? false);
                    $cursor = (string) ($listRes['next_cursor'] ?? '');
                } while ($more && $cursor !== '');

                $chunkEnd = $chunkStart->copy()->subSecond();
            }

            $this->feeDriftDetector->evaluate($shop);
            $this->syncShopProfile($shop);
            $shop->update(['last_synced_at' => now()]);
            $log->update(['status' => 'success', 'records_synced' => $synced, 'finished_at' => now()]);

            return $synced;
        } catch (Throwable $e) {
            $log->update(['status' => 'failed', 'error_message' => $e->getMessage(), 'finished_at' => now()]);
            throw $e;
        }
    }

    public function upsertOrderFromDetail(ShopeeShop $shop, array $orderData): Order
    {
        return DB::transaction(function () use ($shop, $orderData): Order {
            $orderSn = (string) $orderData['order_sn'];
            $status = (string) ($orderData['order_status'] ?? 'UNPAID');
            $existingOrder = Order::query()->where('shopee_order_sn', $orderSn)->first();
            $trackingNo = trim((string) ($orderData['tracking_no'] ?? ''));

            $order = Order::query()->updateOrCreate(
                ['shopee_order_sn' => $orderSn],
                [
                    'shopee_shop_id' => $shop->id,
                    'order_status' => $status,
                    'internal_fulfillment_status' => $this->resolveSyncedInternalStatus(
                        $existingOrder?->internal_fulfillment_status,
                        $status,
                    ),
                    'buyer_username' => $orderData['buyer_username'] ?? null,
                    'recipient_name' => $orderData['recipient_address']['name'] ?? null,
                    'shipping_carrier' => $orderData['shipping_carrier'] ?? null,
                    'tracking_number' => $trackingNo !== '' ? $trackingNo : $existingOrder?->tracking_number,
                    'total_amount' => (float) ($orderData['total_amount'] ?? 0),
                    'order_created_at' => isset($orderData['create_time']) ? Carbon::createFromTimestamp((int) $orderData['create_time'], config('app.timezone')) : now(),
                    'order_paid_at' => ! empty($orderData['pay_time']) ? Carbon::createFromTimestamp((int) $orderData['pay_time'], config('app.timezone')) : null,
                    'completed_at' => $status === 'COMPLETED' ? ($existingOrder?->completed_at ?? now()) : null,
                    'raw_payload' => $orderData,
                ]
            );

            $grossSales = 0.0;
            $totalHpp = 0.0;
            $existingItems = $order->items()->get()->keyBy(fn (OrderItem $i) => $i->shopee_item_id.':'.$i->shopee_model_id);

            foreach ($orderData['item_list'] ?? [] as $item) {
                $itemId = (int) ($item['item_id'] ?? 0);
                $modelId = (int) ($item['model_id'] ?? 0);
                $qty = (int) ($item['model_quantity_purchased'] ?? 1);
                $sellingPrice = (float) ($item['model_discounted_price'] ?? $item['model_original_price'] ?? 0);
                $origPrice = (float) ($item['model_original_price'] ?? $sellingPrice);

                $variant = ProductVariant::query()
                    ->whereHas('product', fn ($q) => $q->where('shopee_shop_id', $shop->id)->where('shopee_item_id', $itemId))
                    ->where('shopee_model_id', $modelId)
                    ->first();

                $existing = $existingItems->get($itemId.':'.$modelId);
                $hppSnap = $existing?->hpp_snapshot ?? (float) ($variant?->hpp_amount ?? 0);
                $packSnap = $existing?->packaging_cost_snapshot ?? (float) ($variant?->packaging_cost ?? 0);

                OrderItem::query()->updateOrCreate(
                    [
                        'order_id' => $order->id,
                        'shopee_item_id' => $itemId,
                        'shopee_model_id' => $modelId,
                    ],
                    [
                        'product_variant_id' => $variant?->id,
                        'sku_snapshot' => ! empty($item['model_sku']) ? $item['model_sku'] : (! empty($item['item_sku']) ? $item['item_sku'] : $variant?->sku),
                        'item_name_snapshot' => $item['item_name'] ?? 'Item #'.$itemId,
                        'variant_name_snapshot' => $item['model_name'] ?? $variant?->variant_name,
                        'quantity' => $qty,
                        'original_price' => $origPrice,
                        'selling_price' => $sellingPrice,
                        'hpp_snapshot' => $hppSnap,
                        'packaging_cost_snapshot' => $packSnap,
                    ]
                );

                $grossSales += $sellingPrice * $qty;
                $totalHpp += ($hppSnap + $packSnap) * $qty;
            }

            if (! in_array($status, ['CANCELLED', 'UNPAID'], true) && (! $order->financial || $order->financial->is_estimated)) {
                $this->saveEstimatedFinancial($shop, $order, $grossSales, $totalHpp);
            }

            return $order->fresh(['items', 'financial']);
        });
    }

    /**
     * Keep local warehouse fulfillment status in sync when Shopee reports handoff, completion, or cancellation.
     */
    private function resolveSyncedInternalStatus(?string $currentInternalStatus, string $shopeeStatus): string
    {
        return match (strtoupper($shopeeStatus)) {
            'CANCELLED' => 'CANCELLED',
            'SHIPPED', 'TO_CONFIRM_RECEIVE', 'COMPLETED' => 'HANDED_OVER',
            'PROCESSED' => in_array($currentInternalStatus, ['LABEL_PRINTED', 'PACKED', 'HANDED_OVER'], true)
                ? (string) $currentInternalStatus
                : 'PACKED',
            default => $currentInternalStatus ?: 'UNPROCESSED',
        };
    }

    public function syncEscrowForOrder(ShopeeShop $shop, Order $order): ?OrderFinancial
    {
        $escrowRes = $this->client->getEscrowDetail($shop, $order->shopee_order_sn);
        $income = $escrowRes['order_income'] ?? null;

        if (! is_array($income)) {
            return null;
        }

        $order->loadMissing('items');
        $grossSales = (float) $order->items->sum(fn (OrderItem $i) => $i->selling_price * $i->quantity);
        $totalHpp = (float) $order->items->sum(fn (OrderItem $i) => $i->lineHppTotal());

        $escrowAmount = (float) ($income['escrow_amount'] ?? 0);
        $commissionFee = (float) ($income['commission_fee'] ?? 0);
        $serviceFee = (float) ($income['service_fee'] ?? 0);
        $txFee = (float) ($income['seller_transaction_fee'] ?? 0);
        $campaignFee = (float) ($income['campaign_fee'] ?? 0);
        $voucherSeller = (float) ($income['voucher_from_seller'] ?? 0);
        $coinCashback = (float) ($income['seller_coin_cash_back'] ?? 0);
        $sellerDiscount = collect($income['items'] ?? [])->sum('seller_discount');

        $financial = OrderFinancial::query()->updateOrCreate(
            ['order_id' => $order->id],
            [
                'seller_gross_sales' => round($grossSales, 2),
                'escrow_amount' => round($escrowAmount, 2),
                'commission_fee' => round($commissionFee, 2),
                'service_fee' => round($serviceFee, 2),
                'seller_transaction_fee' => round($txFee, 2),
                'campaign_fee' => round($campaignFee, 2),
                'voucher_from_seller' => round($voucherSeller, 2),
                'seller_coin_cash_back' => round($coinCashback, 2),
                'seller_discount' => round((float) $sellerDiscount, 2),
                'implicit_total_deduction' => round($grossSales - $escrowAmount, 2),
                'total_hpp' => round($totalHpp, 2),
                'gross_profit' => round($escrowAmount - $totalHpp, 2),
                'is_estimated' => false,
                'raw_escrow_payload' => $escrowRes,
            ]
        );

        $order->update(['escrow_synced_at' => now()]);

        return $financial;
    }

    private function syncProductVariants(ShopeeShop $shop, Product $product, array $base): void
    {
        if (! $product->has_model) {
            $price = $base['price_info'][0] ?? [];
            $stock = $base['stock_info_v2']['summary_info']['total_available_stock'] ?? 0;

            $variant = ProductVariant::query()->updateOrCreate(
                [
                    'product_id' => $product->id,
                    'shopee_model_id' => 0,
                ],
                [
                    'sku' => $base['item_sku'] ?? null,
                    'variant_name' => 'Default',
                    'original_price' => (float) ($price['original_price'] ?? 0),
                    'current_price' => (float) ($price['current_price'] ?? $price['original_price'] ?? 0),
                    'stock' => (int) $stock,
                ]
            );

            $this->linkUnmatchedOrderItems($shop, $product, $variant);

            return;
        }

        $modelRes = $this->client->getModelList($shop, $product->shopee_item_id);
        foreach ($modelRes['model'] ?? [] as $model) {
            $price = $model['price_info'][0] ?? [];
            $stock = $model['stock_info_v2']['summary_info']['total_available_stock'] ?? 0;

            $variant = ProductVariant::query()->updateOrCreate(
                [
                    'product_id' => $product->id,
                    'shopee_model_id' => (int) $model['model_id'],
                ],
                [
                    'sku' => $model['model_sku'] ?? null,
                    'variant_name' => $model['model_name'] ?? 'Varian',
                    'original_price' => (float) ($price['original_price'] ?? 0),
                    'current_price' => (float) ($price['current_price'] ?? $price['original_price'] ?? 0),
                    'stock' => (int) $stock,
                ]
            );

            $this->linkUnmatchedOrderItems($shop, $product, $variant);
        }
    }

    /** Backfill product_variant_id on previously synced order items once a new Shopee product or model is imported. */
    private function linkUnmatchedOrderItems(ShopeeShop $shop, Product $product, ProductVariant $variant): void
    {
        OrderItem::query()
            ->whereNull('product_variant_id')
            ->where('shopee_item_id', $product->shopee_item_id)
            ->where('shopee_model_id', $variant->shopee_model_id)
            ->whereHas('order', fn ($q) => $q->where('shopee_shop_id', $shop->id))
            ->update(['product_variant_id' => $variant->id]);
    }

    private function saveEstimatedFinancial(ShopeeShop $shop, Order $order, float $grossSales, float $totalHpp): void
    {
        $config = ShopFeeConfig::query()
            ->where('shopee_shop_id', $shop->id)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->first();

        $commission = $config ? round($grossSales * ($config->commission_rate / 100), 2) : 0.0;
        $service = $config ? round($grossSales * ($config->service_fee_rate / 100), 2) : 0.0;
        $tx = $config ? round($grossSales * ($config->transaction_fee_rate / 100), 2) : 0.0;
        $fixed = $config ? $config->totalFixedFee() : 0.0;
        $escrowEst = round($grossSales - $commission - $service - $tx - $fixed, 2);

        OrderFinancial::query()->updateOrCreate(
            ['order_id' => $order->id],
            [
                'seller_gross_sales' => round($grossSales, 2),
                'escrow_amount' => $escrowEst,
                'commission_fee' => $commission,
                'service_fee' => $service,
                'seller_transaction_fee' => $tx,
                'campaign_fee' => $fixed,
                'implicit_total_deduction' => round($grossSales - $escrowEst, 2),
                'total_hpp' => round($totalHpp, 2),
                'gross_profit' => round($escrowEst - $totalHpp, 2),
                'is_estimated' => true,
            ]
        );
    }
}
