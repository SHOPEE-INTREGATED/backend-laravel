<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Analytics\SalesAnalyticsService;
use App\Services\Shopee\ActiveShopResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnalyticsController extends Controller
{
    public function __construct(
        private readonly ActiveShopResolver $shopResolver,
        private readonly SalesAnalyticsService $analytics,
    ) {}

    public function strategy(Request $request): JsonResponse
    {
        $shop = $this->shopResolver->resolve();
        $range = $this->analytics->resolveDateRange($request, 30, 365);

        return response()->json([
            'period_days' => $range['days'],
            'period' => [
                'from' => $range['from']->toDateString(),
                'to' => $range['to']->toDateString(),
                'days' => $range['days'],
                'is_custom' => $range['is_custom'],
            ],
            'summary' => $this->analytics->summary($shop, $range['from'], $range['to']),
            'strategy' => $this->analytics->strategyMetrics($shop, $range['from'], $range['to']),
            'ranking_asc' => $this->analytics->productRanking($shop, $range['from'], $range['to'], 'asc'),
            'ranking_desc' => $this->analytics->productRanking($shop, $range['from'], $range['to'], 'desc'),
        ]);
    }
}
