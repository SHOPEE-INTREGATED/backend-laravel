<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FeeDriftAlert;
use App\Models\ShopFeeConfig;
use App\Services\Analytics\FeeDriftDetectorService;
use App\Services\Shopee\ActiveShopResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FeeConfigController extends Controller
{
    public function __construct(
        private readonly ActiveShopResolver $shopResolver,
        private readonly FeeDriftDetectorService $driftDetector,
    ) {}

    public function index(): JsonResponse
    {
        $shop = $this->shopResolver->resolve();

        return response()->json([
            'fee_configs' => ShopFeeConfig::query()
                ->where('shopee_shop_id', $shop->id)
                ->orderByDesc('is_default')
                ->orderByDesc('id')
                ->get(),
            'drift_alerts' => FeeDriftAlert::query()
                ->with('feeConfig')
                ->where('shopee_shop_id', $shop->id)
                ->latest('detected_at')
                ->limit(15)
                ->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateFeePayload($request);
        $shop = $this->shopResolver->resolve();

        if (! empty($validated['is_default'])) {
            ShopFeeConfig::query()->where('shopee_shop_id', $shop->id)->update(['is_default' => false]);
        }

        $config = ShopFeeConfig::query()->create(array_merge($validated, [
            'shopee_shop_id' => $shop->id,
            'is_active' => true,
        ]));

        return response()->json([
            'message' => 'Konfigurasi tarif potongan berhasil ditambahkan.',
            'fee_config' => $config,
        ], 201);
    }

    public function update(Request $request, ShopFeeConfig $feeConfig): JsonResponse
    {
        $validated = $this->validateFeePayload($request);

        if (! empty($validated['is_default'])) {
            ShopFeeConfig::query()
                ->where('shopee_shop_id', $feeConfig->shopee_shop_id)
                ->where('id', '!=', $feeConfig->id)
                ->update(['is_default' => false]);
        }

        $feeConfig->update($validated);

        return response()->json([
            'message' => 'Konfigurasi tarif potongan berhasil diperbarui.',
            'fee_config' => $feeConfig->fresh(),
        ]);
    }

    public function detectDrift(): JsonResponse
    {
        $shop = $this->shopResolver->resolve();
        $alert = $this->driftDetector->evaluate($shop);

        return response()->json([
            'message' => $alert
                ? 'Terdeteksi selisih tarif potongan Shopee aktual terhadap setting aktif.'
                : 'Tidak ada selisih signifikan antara tarif setting dan data escrow terbaru.',
            'alert' => $alert,
        ]);
    }

    public function applyDriftAlert(FeeDriftAlert $alert): JsonResponse
    {
        $config = $this->driftDetector->applyAlert($alert);

        return response()->json([
            'message' => 'Tarif potongan aktual telah disinkronkan ke konfigurasi kalkulator.',
            'fee_config' => $config,
            'alert' => $alert->fresh(),
        ]);
    }

    public function dismissDriftAlert(FeeDriftAlert $alert): JsonResponse
    {
        $alert->update([
            'status' => 'dismissed',
            'resolved_at' => now(),
        ]);

        return response()->json([
            'message' => 'Peringatan perubahan tarif diabaikan.',
            'alert' => $alert->fresh(),
        ]);
    }

    private function validateFeePayload(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'is_default' => ['sometimes', 'boolean'],
            'commission_rate' => ['required', 'numeric', 'min:0', 'max:50'],
            'fixed_fee_per_order' => ['required', 'numeric', 'min:0'],
            'program_fees' => ['nullable', 'array'],
            'program_fees.*.key' => ['required_with:program_fees', 'string', 'max:60'],
            'program_fees.*.label' => ['sometimes', 'string', 'max:120'],
            'program_fees.*.enabled' => ['required_with:program_fees', 'boolean'],
            'program_fees.*.rate' => ['required_with:program_fees', 'numeric', 'min:0', 'max:50'],
            'effective_from' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $programFees = ShopFeeConfig::normalizeProgramFees($validated['program_fees'] ?? null);
        $serviceFeeTotal = round(
            (float) collect($programFees)->where('enabled', true)->sum('rate'),
            4,
        );

        return [
            'name' => $validated['name'] ?? 'Skema Potongan Shopee',
            'is_default' => (bool) ($validated['is_default'] ?? true),
            'commission_rate' => round((float) $validated['commission_rate'], 4),
            'service_fee_rate' => $serviceFeeTotal,
            'transaction_fee_rate' => 0.0,
            'ads_buffer_rate' => 0.0,
            'fixed_fee_per_order' => round((float) $validated['fixed_fee_per_order'], 2),
            'extra_fees' => [],
            'program_fees' => $programFees,
            'effective_from' => $validated['effective_from'] ?? now()->toDateString(),
            'notes' => $validated['notes'] ?? null,
        ];
    }
}
