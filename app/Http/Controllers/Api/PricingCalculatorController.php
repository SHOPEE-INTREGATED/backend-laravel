<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProductVariant;
use App\Models\ShopFeeConfig;
use App\Services\Analytics\PricingRecommenderService;
use App\Services\Shopee\ActiveShopResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class PricingCalculatorController extends Controller
{
    public function __construct(
        private readonly ActiveShopResolver $shopResolver,
        private readonly PricingRecommenderService $recommender,
    ) {}

    public function index(): JsonResponse
    {
        $shop = $this->shopResolver->resolve();

        return response()->json([
            'fee_configs' => ShopFeeConfig::query()
                ->where('shopee_shop_id', $shop->id)
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->get(),
            'variants' => ProductVariant::query()
                ->with('product:id,item_name,shopee_shop_id,status')
                ->whereHas('product', fn ($q) => $q->where('shopee_shop_id', $shop->id))
                ->orderBy('sku')
                ->get(),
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
