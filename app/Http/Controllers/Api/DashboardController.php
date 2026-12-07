<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FeeDriftAlert;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Services\Analytics\SalesAnalyticsService;
use App\Services\Shopee\ActiveShopResolver;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        private readonly ActiveShopResolver $shopResolver,
        private readonly SalesAnalyticsService $analytics,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $shop = $this->shopResolver->resolve();
        $granularity = in_array($request->query('granularity'), ['day', 'week', 'month'], true)
            ? (string) $request->query('granularity')
            : 'day';

        $defaultDays = match ($granularity) {
            'month' => 180,
            'week' => 84,
            default => 30,
        };

        $range = $this->analytics->resolveDateRange($request, $defaultDays, 365);
        $from = $range['from'];
        $to = $range['to'];
        $today = Carbon::now('Asia/Jakarta');

        return response()->json([
            'shop' => [
                'id' => $shop->id,
                'shop_id' => $shop->shop_id,
                'shop_name' => $shop->shop_name,
                'status' => $shop->status,
                'is_sandbox' => $shop->is_sandbox,
                'last_synced_at' => $shop->last_synced_at,
                'auth_expires_at' => $shop->auth_expires_at,
            ],
            'kpi_today' => $this->analytics->summary($shop, $today->copy(), $today->copy()),
            'kpi_week' => $this->analytics->summary($shop, $today->copy()->startOfWeek(Carbon::MONDAY), $today->copy()),
            'kpi_month' => $this->analytics->summary($shop, $today->copy()->startOfMonth(), $today->copy()),
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'days' => $range['days'],
                'is_custom' => $range['is_custom'],
            ],
            'period_summary' => $this->analytics->summary($shop, $from, $to),
            'sales_trend' => $this->analytics->salesTrend($shop, $granularity, $from, $to),
            'pending_drift_alert' => FeeDriftAlert::query()
                ->with('feeConfig')
                ->where('shopee_shop_id', $shop->id)
                ->where('status', 'pending')
                ->latest('detected_at')
                ->first(),
            'alerts' => [
                'ready_to_ship_count' => Order::query()
                    ->where('shopee_shop_id', $shop->id)
                    ->where('order_status', 'READY_TO_SHIP')
                    ->count(),
                'processed_orders_count' => Order::query()
                    ->where('shopee_shop_id', $shop->id)
                    ->where('order_status', 'PROCESSED')
                    ->count(),
                'low_stock_threshold' => ProductVariant::LOW_STOCK_THRESHOLD,
                'low_stock_count' => ProductVariant::query()
                    ->whereHas('product', fn ($q) => $q->where('shopee_shop_id', $shop->id))
                    ->whereBetween('stock', [1, ProductVariant::LOW_STOCK_THRESHOLD])
                    ->count(),
                'out_of_stock_count' => ProductVariant::query()
                    ->whereHas('product', fn ($q) => $q->where('shopee_shop_id', $shop->id))
                    ->where('stock', '<=', 0)
                    ->count(),
            ],
        ]);
    }
}
