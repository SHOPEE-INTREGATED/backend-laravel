<?php

namespace App\Services\Analytics;

use App\Models\OperationalExpense;
use App\Models\Order;
use App\Models\OrderFinancial;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\ShopeeShop;
use App\Models\ShopFeeConfig;
use Carbon\Carbon;
use Illuminate\Http\Request;

class SalesAnalyticsService
{
    /**
     * Resolve an Asia/Jakarta date range from either custom `from`/`to` dates or a `days` lookback.
     *
     * @return array{from: Carbon, to: Carbon, days: int, is_custom: bool}
     */
    public function resolveDateRange(Request $request, int $defaultDays = 30, int $maxDays = 365): array
    {
        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:'.$maxDays],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
        ]);

        if (! empty($validated['from']) && ! empty($validated['to'])) {
            $from = Carbon::createFromFormat('Y-m-d', $validated['from'], 'Asia/Jakarta')->startOfDay();
            $to = Carbon::createFromFormat('Y-m-d', $validated['to'], 'Asia/Jakarta')->endOfDay();

            return [
                'from' => $from,
                'to' => $to,
                'days' => (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1,
                'is_custom' => true,
            ];
        }

        $days = max(1, min($maxDays, (int) ($validated['days'] ?? $defaultDays)));
        $to = Carbon::now('Asia/Jakarta');
        $from = $to->copy()->subDays($days - 1);

        return [
            'from' => $from,
            'to' => $to,
            'days' => $days,
            'is_custom' => false,
        ];
    }

    public function summary(ShopeeShop $shop, Carbon $from, Carbon $to): array
    {
        $orders = Order::query()
            ->with('financial')
            ->where('shopee_shop_id', $shop->id)
            ->whereBetween('order_created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->whereNotIn('order_status', ['CANCELLED', 'UNPAID'])
            ->get();

        $totalOrders = $orders->count();
        $completedOrders = $orders->where('order_status', 'COMPLETED')->count();
        $pendingShipment = $orders->where('order_status', 'READY_TO_SHIP')->count();

        $grossSales = round((float) $orders->sum(fn (Order $o) => $o->financial?->seller_gross_sales ?? $o->total_amount), 2);
        $escrowTotal = round((float) $orders->sum(fn (Order $o) => $o->financial?->escrow_amount ?? 0), 2);
        $totalHpp = round((float) $orders->sum(fn (Order $o) => $o->financial?->total_hpp ?? 0), 2);
        $grossProfit = round((float) $orders->sum(fn (Order $o) => $o->financial?->gross_profit ?? 0), 2);
        $totalShopeeDeductions = round($grossSales - $escrowTotal, 2);

        $expenses = (float) OperationalExpense::query()
            ->where('shopee_shop_id', $shop->id)
            ->where('expense_date', '>=', $from->toDateString())
            ->where('expense_date', '<', $to->copy()->addDay()->toDateString())
            ->sum('amount');

        $netProfit = round($grossProfit - $expenses, 2);
        $netMarginPercent = $grossSales > 0 ? round(($netProfit / $grossSales) * 100.0, 2) : 0.0;

        return [
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ],
            'total_orders' => $totalOrders,
            'completed_orders' => $completedOrders,
            'pending_shipment_orders' => $pendingShipment,
            'gross_sales' => $grossSales,
            'escrow_total' => $escrowTotal,
            'total_shopee_deductions' => $totalShopeeDeductions,
            'total_hpp' => $totalHpp,
            'gross_profit' => $grossProfit,
            'operational_expenses' => round($expenses, 2),
            'net_profit' => $netProfit,
            'net_margin_percent' => $netMarginPercent,
        ];
    }

    public function salesTrend(ShopeeShop $shop, string $granularity, Carbon $from, Carbon $to): array
    {
        $orders = Order::query()
            ->with('financial')
            ->where('shopee_shop_id', $shop->id)
            ->whereBetween('order_created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->whereNotIn('order_status', ['CANCELLED', 'UNPAID'])
            ->orderBy('order_created_at')
            ->get();

        $expensesByBucket = OperationalExpense::query()
            ->where('shopee_shop_id', $shop->id)
            ->where('expense_date', '>=', $from->toDateString())
            ->where('expense_date', '<', $to->copy()->addDay()->toDateString())
            ->get()
            ->groupBy(fn (OperationalExpense $e) => $this->bucketKey($e->expense_date->copy(), $granularity));

        $grouped = $orders->groupBy(function (Order $order) use ($granularity) {
            $localDate = $order->order_created_at->copy()->timezone('Asia/Jakarta');

            return $this->bucketKey($localDate, $granularity);
        });

        $series = [];
        $buckets = $grouped->keys()->merge($expensesByBucket->keys())->unique()->sort();
        foreach ($buckets as $bucket) {
            $bucketOrders = $grouped->get($bucket, collect());
            $sales = round((float) $bucketOrders->sum(fn (Order $o) => $o->financial?->seller_gross_sales ?? $o->total_amount), 2);
            $grossProfit = round((float) $bucketOrders->sum(fn (Order $o) => $o->financial?->gross_profit ?? 0), 2);
            $expenseAmount = round((float) ($expensesByBucket->get($bucket)?->sum('amount') ?? 0), 2);

            $series[] = [
                'bucket' => $bucket,
                'orders_count' => $bucketOrders->count(),
                'gross_sales' => $sales,
                'gross_profit' => $grossProfit,
                'expenses' => $expenseAmount,
                'net_profit' => round($grossProfit - $expenseAmount, 2),
            ];
        }

        return $series;
    }

    public function productRanking(ShopeeShop $shop, Carbon $from, Carbon $to, string $sort = 'asc'): array
    {
        $variants = ProductVariant::query()
            ->with('product')
            ->whereHas('product', fn ($q) => $q->where('shopee_shop_id', $shop->id))
            ->get();

        $shopDefaultFeeConfig = ShopFeeConfig::query()
            ->where('shopee_shop_id', $shop->id)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->first();

        $salesByVariant = OrderItem::query()
            ->selectRaw(
                'order_items.product_variant_id, '.
                'SUM(order_items.quantity) as qty_sold, '.
                'SUM(order_items.selling_price * order_items.quantity) as revenue, '.
                'SUM((order_items.hpp_snapshot + order_items.packaging_cost_snapshot) * order_items.quantity) as hpp_cost, '.
                'COUNT(DISTINCT orders.id) as order_count, '.
                'SUM(CASE WHEN COALESCE(order_financials.seller_gross_sales, 0) > 0 '.
                'THEN order_financials.escrow_amount * ((order_items.selling_price * order_items.quantity * 1.0) / order_financials.seller_gross_sales) '.
                'ELSE NULL END) as allocated_escrow, '.
                'MAX(orders.order_created_at) as last_sold_at'
            )
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('order_financials', 'order_financials.order_id', '=', 'orders.id')
            ->where('orders.shopee_shop_id', $shop->id)
            ->whereBetween('orders.order_created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->whereNotIn('orders.order_status', ['CANCELLED', 'UNPAID'])
            ->whereNotNull('order_items.product_variant_id')
            ->groupBy('order_items.product_variant_id')
            ->get()
            ->keyBy('product_variant_id');

        $rows = $variants->map(function (ProductVariant $variant) use ($salesByVariant, $shopDefaultFeeConfig) {
            $stat = $salesByVariant->get($variant->id);
            $qtySold = (int) ($stat->qty_sold ?? 0);
            $orderCount = (int) ($stat->order_count ?? 0);
            $revenue = round((float) ($stat->revenue ?? 0), 2);
            $hppCost = round((float) ($stat->hpp_cost ?? 0), 2);
            $estimatedEscrow = $this->estimateVariantNetEscrow(
                $variant,
                $revenue,
                $orderCount,
                isset($stat?->allocated_escrow) ? (float) $stat->allocated_escrow : null,
                $shopDefaultFeeConfig,
            );
            $estimatedMargin = $revenue > 0 ? round((($estimatedEscrow - $hppCost) / $revenue) * 100, 2) : 0.0;
            $trappedCapital = $variant->trappedCapital();

            return [
                'variant_id' => $variant->id,
                'product_id' => $variant->product_id,
                'product_status' => $variant->product->status,
                'sku' => $variant->sku,
                'item_name' => $variant->product->item_name,
                'variant_name' => $variant->variant_name,
                'original_price' => (float) $variant->original_price,
                'current_price' => (float) $variant->current_price,
                'hpp_amount' => (float) $variant->hpp_amount,
                'packaging_cost' => (float) $variant->packaging_cost,
                'unit_hpp' => $variant->totalUnitHpp(),
                'target_margin_percent' => (float) $variant->target_margin_percent,
                'stock' => (int) $variant->stock,
                'trapped_capital' => $trappedCapital,
                'qty_sold_period' => $qtySold,
                'total_sold_shopee' => (int) $variant->product->total_sold_shopee,
                'revenue_period' => $revenue,
                'estimated_margin_percent' => $estimatedMargin,
                'last_sold_at' => $stat?->last_sold_at,
            ];
        });

        return ($sort === 'desc' ? $rows->sortByDesc('qty_sold_period') : $rows->sortBy('qty_sold_period'))
            ->values()
            ->all();
    }

    public function strategyMetrics(ShopeeShop $shop, Carbon $from, Carbon $to): array
    {
        $ranking = collect($this->productRanking($shop, $from, $to, 'desc'));
        $avgQty = $ranking->avg('qty_sold_period') ?: 1;
        $avgMargin = $ranking->avg('estimated_margin_percent') ?: 15;

        $quadrant = $ranking->map(function (array $row) use ($avgQty, $avgMargin) {
            $highVolume = $row['qty_sold_period'] >= $avgQty;
            $highMargin = $row['estimated_margin_percent'] >= $avgMargin;

            $label = match (true) {
                $highVolume && $highMargin => 'Star (Scale Iklan)',
                $highVolume && ! $highMargin => 'Cash Cow Tipis (Evaluasi Harga/HPP)',
                ! $highVolume && $highMargin => 'Potensial (Dorong Promo/Bundling)',
                default => 'Slow Moving (Cuci Gudang)',
            };

            return array_merge($row, ['quadrant_label' => $label]);
        })->values()->all();

        $orders = Order::query()
            ->where('shopee_shop_id', $shop->id)
            ->whereBetween('order_created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->whereNotIn('order_status', ['CANCELLED', 'UNPAID'])
            ->get(['order_created_at']);

        // Day of week (0=Mon .. 6=Sun) x Hour (0..23)
        $heatmap = [];
        foreach ($orders as $order) {
            $dt = $order->order_created_at->copy()->timezone('Asia/Jakarta');
            $dayIdx = $dt->dayOfWeekIso - 1;
            $hour = (int) $dt->hour;
            $key = $dayIdx.'-'.$hour;
            $heatmap[$key] = ($heatmap[$key] ?? 0) + 1;
        }

        $heatmapPoints = [];
        for ($d = 0; $d < 7; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $heatmapPoints[] = [$h, $d, $heatmap[$d.'-'.$h] ?? 0];
            }
        }

        $financials = OrderFinancial::query()
            ->whereHas('order', fn ($q) => $q
                ->where('shopee_shop_id', $shop->id)
                ->whereBetween('order_created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
                ->whereNotIn('order_status', ['CANCELLED', 'UNPAID']))
            ->get();

        $feeBreakdown = [
            ['name' => 'Komisi Marketplace', 'value' => round((float) $financials->sum('commission_fee'), 2)],
            ['name' => 'Biaya Layanan Program', 'value' => round((float) $financials->sum('service_fee'), 2)],
            ['name' => 'Biaya Transaksi', 'value' => round((float) $financials->sum('seller_transaction_fee'), 2)],
            ['name' => 'Biaya Campaign / Tetap', 'value' => round((float) $financials->sum('campaign_fee'), 2)],
            ['name' => 'Voucher & Koin Seller', 'value' => round((float) ($financials->sum('voucher_from_seller') + $financials->sum('seller_coin_cash_back')), 2)],
        ];

        return [
            'quadrant_thresholds' => [
                'avg_qty' => round((float) $avgQty, 2),
                'avg_margin_percent' => round((float) $avgMargin, 2),
            ],
            'product_quadrant' => $quadrant,
            'hourly_heatmap' => $heatmapPoints,
            'fee_breakdown' => $feeBreakdown,
        ];
    }

    private function estimateVariantNetEscrow(
        ProductVariant $variant,
        float $revenue,
        int $orderCount,
        ?float $allocatedEscrow,
        ?ShopFeeConfig $shopDefaultFeeConfig,
    ): float {
        if ($revenue <= 0) {
            return 0.0;
        }

        // Priority 1: Variant's own saved Shopee fee schema configured in Perhitungan HPP
        $variantFee = $variant->resolveShopeeFeeConfig();
        if ($variantFee->totalPercentRate() > 0 || $variantFee->totalFixedFee() > 0) {
            $percentFee = $revenue * ($variantFee->totalPercentRate() / 100.0);
            $fixedFee = $variantFee->totalFixedFee() * max(1, $orderCount);

            return max(0.0, round($revenue - $percentFee - $fixedFee, 2));
        }

        // Priority 2: Proportional actual/estimated escrow recorded on matching orders
        if ($allocatedEscrow !== null && $allocatedEscrow > 0) {
            return round($allocatedEscrow, 2);
        }

        // Priority 3: Active default ShopFeeConfig
        if ($shopDefaultFeeConfig && ($shopDefaultFeeConfig->totalPercentRate() > 0 || $shopDefaultFeeConfig->totalFixedFee() > 0)) {
            $percentFee = $revenue * ($shopDefaultFeeConfig->totalPercentRate() / 100.0);
            $fixedFee = $shopDefaultFeeConfig->totalFixedFee() * max(1, $orderCount);

            return max(0.0, round($revenue - $percentFee - $fixedFee, 2));
        }

        // Fallback when no fee schema or order financial history exists yet
        return round($revenue * 0.86, 2);
    }

    private function bucketKey(Carbon $date, string $granularity): string
    {
        return match ($granularity) {
            'week' => $date->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
            'month' => $date->format('Y-m'),
            default => $date->toDateString(),
        };
    }
}
