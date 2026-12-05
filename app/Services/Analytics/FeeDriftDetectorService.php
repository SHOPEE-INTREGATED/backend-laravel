<?php

namespace App\Services\Analytics;

use App\Models\FeeDriftAlert;
use App\Models\OrderFinancial;
use App\Models\ShopeeShop;
use App\Models\ShopFeeConfig;
use Illuminate\Support\Facades\DB;

class FeeDriftDetectorService
{
    public function evaluate(ShopeeShop $shop): ?FeeDriftAlert
    {
        $config = ShopFeeConfig::query()
            ->where('shopee_shop_id', $shop->id)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->first();

        if (! $config) {
            return null;
        }

        $sampleSize = max(5, (int) config('shopee.fee_drift_sample_size', 20));
        $thresholdPercent = (float) config('shopee.fee_drift_threshold_percent', 0.50);

        $samples = OrderFinancial::query()
            ->whereHas('order', fn ($q) => $q->where('shopee_shop_id', $shop->id)->where('order_status', 'COMPLETED'))
            ->where('is_estimated', false)
            ->where('seller_gross_sales', '>', 0)
            ->latest('id')
            ->limit($sampleSize)
            ->get();

        if ($samples->count() < 5) {
            return null;
        }

        $totalSales = (float) $samples->sum('seller_gross_sales');
        $totalPercentFees = (float) $samples->sum(fn (OrderFinancial $f) => $f->commission_fee + $f->service_fee + $f->seller_transaction_fee);
        $avgFixedFee = round((float) $samples->avg('campaign_fee'), 2);

        $observedPercentRate = $totalSales > 0 ? round(($totalPercentFees / $totalSales) * 100.0, 4) : 0.0;

        // Configured marketplace rate excludes seller's voluntary ads_buffer_rate when comparing against order escrow fees
        $configuredMarketplaceRate = round(
            $config->commission_rate
            + $config->service_fee_rate
            + $config->transaction_fee_rate
            + collect($config->extra_fees ?? [])->where('type', 'percent')->sum('value'),
            4,
        );

        $configuredFixedFee = $config->totalFixedFee();
        $rateDiff = abs($observedPercentRate - $configuredMarketplaceRate);
        $fixedDiff = abs($avgFixedFee - $configuredFixedFee);

        if ($rateDiff < $thresholdPercent && $fixedDiff < 250.0) {
            return null;
        }

        $existingPending = FeeDriftAlert::query()
            ->where('shopee_shop_id', $shop->id)
            ->where('status', 'pending')
            ->latest('detected_at')
            ->first();

        $payload = [
            'shop_fee_config_id' => $config->id,
            'configured_rate' => $configuredMarketplaceRate,
            'observed_rate' => $observedPercentRate,
            'configured_fixed_fee' => $configuredFixedFee,
            'observed_fixed_fee' => $avgFixedFee,
            'sample_order_count' => $samples->count(),
            'status' => 'pending',
            'detected_at' => now(),
            'details' => [
                'rate_diff_percent' => round($observedPercentRate - $configuredMarketplaceRate, 4),
                'fixed_diff_amount' => round($avgFixedFee - $configuredFixedFee, 2),
                'avg_commission_rate' => $totalSales > 0 ? round(($samples->sum('commission_fee') / $totalSales) * 100, 4) : 0,
                'avg_service_rate' => $totalSales > 0 ? round(($samples->sum('service_fee') / $totalSales) * 100, 4) : 0,
                'avg_transaction_rate' => $totalSales > 0 ? round(($samples->sum('seller_transaction_fee') / $totalSales) * 100, 4) : 0,
            ],
        ];

        if ($existingPending) {
            $existingPending->update($payload);

            return $existingPending->fresh();
        }

        return FeeDriftAlert::query()->create(array_merge([
            'shopee_shop_id' => $shop->id,
        ], $payload));
    }

    public function applyAlert(FeeDriftAlert $alert): ShopFeeConfig
    {
        return DB::transaction(function () use ($alert): ShopFeeConfig {
            $config = $alert->feeConfig ?: ShopFeeConfig::query()
                ->where('shopee_shop_id', $alert->shopee_shop_id)
                ->where('is_active', true)
                ->firstOrFail();

            $details = $alert->details ?? [];

            $config->update([
                'commission_rate' => $details['avg_commission_rate'] ?? $config->commission_rate,
                'service_fee_rate' => $details['avg_service_rate'] ?? $config->service_fee_rate,
                'transaction_fee_rate' => $details['avg_transaction_rate'] ?? $config->transaction_fee_rate,
                'fixed_fee_per_order' => $alert->observed_fixed_fee,
                'effective_from' => now()->toDateString(),
            ]);

            $alert->update([
                'status' => 'applied',
                'resolved_at' => now(),
            ]);

            return $config->fresh();
        });
    }
}
