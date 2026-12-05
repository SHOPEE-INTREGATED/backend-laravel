<?php

namespace App\Services\Analytics;

use App\Models\ShopFeeConfig;
use InvalidArgumentException;

class PricingRecommenderService
{
    public function recommend(
        float $hppAmount,
        float $packagingCost,
        ShopFeeConfig $feeConfig,
        float $targetMarginPercent,
    ): array {
        $unitHpp = round($hppAmount + $packagingCost, 2);
        $percentRateTotal = $feeConfig->totalPercentRate();
        $percentDecimal = $percentRateTotal / 100.0;
        $fixedFee = $feeConfig->totalFixedFee();
        $targetDecimal = $targetMarginPercent / 100.0;

        if ($percentDecimal >= 1.0) {
            throw new InvalidArgumentException('Total persentase biaya Shopee tidak boleh >= 100%.');
        }

        $bepPrice = ($unitHpp + $fixedFee) / (1.0 - $percentDecimal);
        $denominator = 1.0 - $percentDecimal - $targetDecimal;

        if ($denominator <= 0.0) {
            throw new InvalidArgumentException('Kombinasi total potongan Shopee + target profit tidak boleh >= 100%.');
        }

        $recommendedPrice = ($unitHpp + $fixedFee) / $denominator;

        // Round up to nearest Rp 100 for practical marketplace pricing
        $recommendedRounded = ceil($recommendedPrice / 100) * 100;
        $bepRounded = ceil($bepPrice / 100) * 100;

        $breakdown = $this->simulateAtPrice($recommendedRounded, $hppAmount, $packagingCost, $feeConfig);

        return [
            'unit_hpp' => $unitHpp,
            'fee_percent_rate' => $percentRateTotal,
            'fixed_fee_per_order' => $fixedFee,
            'target_percent' => $targetMarginPercent,
            'break_even_price' => (float) $bepRounded,
            'recommended_price' => (float) $recommendedRounded,
            'simulation' => $breakdown,
        ];
    }

    public function simulateAtPrice(
        float $sellingPrice,
        float $hppAmount,
        float $packagingCost,
        ShopFeeConfig $feeConfig,
    ): array {
        $unitHpp = round($hppAmount + $packagingCost, 2);
        $percentRateTotal = $feeConfig->totalPercentRate();
        $fixedFee = $feeConfig->totalFixedFee();

        $percentDeduction = round($sellingPrice * ($percentRateTotal / 100.0), 2);
        $totalDeduction = round($percentDeduction + $fixedFee, 2);
        $estimatedEscrow = round($sellingPrice - $totalDeduction, 2);
        $netProfit = round($estimatedEscrow - $unitHpp, 2);
        $netMarginPercent = $sellingPrice > 0 ? round(($netProfit / $sellingPrice) * 100.0, 2) : 0.0;
        $markupPercent = $unitHpp > 0 ? round(($netProfit / $unitHpp) * 100.0, 2) : 0.0;

        return [
            'selling_price' => round($sellingPrice, 2),
            'unit_hpp' => $unitHpp,
            'shopee_percent_deduction' => $percentDeduction,
            'fixed_fee_deduction' => $fixedFee,
            'total_deduction' => $totalDeduction,
            'estimated_escrow' => $estimatedEscrow,
            'estimated_net_profit' => $netProfit,
            'net_margin_percent' => $netMarginPercent,
            'markup_on_hpp_percent' => $markupPercent,
            'is_loss' => $netProfit < 0,
        ];
    }
}
