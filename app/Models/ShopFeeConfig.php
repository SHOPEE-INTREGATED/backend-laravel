<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopFeeConfig extends Model
{
    public const PROGRAM_FEE_DEFINITIONS = [
        ['key' => 'gratis_ongkir_xtra', 'label' => 'Gratis Ongkir XTRA'],
        ['key' => 'promo_xtra', 'label' => 'Promo XTRA / Promo XTRA+'],
        ['key' => 'live_video_xtra', 'label' => 'Shopee Live XTRA / Video XTRA'],
        ['key' => 'spaylater_xtra', 'label' => 'SPayLater XTRA 0%'],
        ['key' => 'preorder', 'label' => 'Produk Pre-Order'],
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'commission_rate' => 'float',
            'service_fee_rate' => 'float',
            'transaction_fee_rate' => 'float',
            'ads_buffer_rate' => 'float',
            'fixed_fee_per_order' => 'float',
            'extra_fees' => 'array',
            'effective_from' => 'date',
        ];
    }

    /**
     * Shared validation rules for Shopee fee schema payloads (Sections A & B).
     *
     * @return array<string, array<int, string>>
     */
    public static function schemaValidationRules(): array
    {
        return [
            'commission_rate' => ['required', 'numeric', 'min:0', 'max:50'],
            'fixed_fee_per_order' => ['required', 'numeric', 'min:0'],
            'program_fees' => ['nullable', 'array'],
            'program_fees.*.key' => ['required_with:program_fees', 'string', 'max:60'],
            'program_fees.*.label' => ['sometimes', 'string', 'max:120'],
            'program_fees.*.enabled' => ['sometimes', 'boolean'],
            'program_fees.*.rate' => ['required_with:program_fees', 'numeric', 'min:0', 'max:50'],
        ];
    }

    /**
     * Normalize validated Sections A & B fee input into a canonical fee structure.
     *
     * @param  array<string, mixed>  $validated
     * @return array{
     *   commission_rate: float,
     *   service_fee_rate: float,
     *   transaction_fee_rate: float,
     *   ads_buffer_rate: float,
     *   fixed_fee_per_order: float,
     *   extra_fees: array<int, mixed>,
     *   program_fees: array<int, array{key: string, label: string, enabled: bool, rate: float}>
     * }
     */
    public static function buildNormalizedSchema(array $validated): array
    {
        $programFees = self::normalizeProgramFees($validated['program_fees'] ?? null);
        $serviceFeeTotal = round(
            (float) collect($programFees)->where('enabled', true)->sum('rate'),
            4,
        );

        return [
            'commission_rate' => round((float) $validated['commission_rate'], 4),
            'service_fee_rate' => $serviceFeeTotal,
            'transaction_fee_rate' => 0.0,
            'ads_buffer_rate' => 0.0,
            'fixed_fee_per_order' => round((float) $validated['fixed_fee_per_order'], 2),
            'extra_fees' => [],
            'program_fees' => $programFees,
        ];
    }

    /**
     * Build the zero-initialized list of optional Shopee program fees.
     *
     * @return array<int, array{key: string, label: string, enabled: bool, rate: float}>
     */
    public static function defaultProgramFees(): array
    {
        return array_map(
            static fn (array $def): array => [
                'key' => $def['key'],
                'label' => $def['label'],
                'enabled' => false,
                'rate' => 0.0,
            ],
            self::PROGRAM_FEE_DEFINITIONS,
        );
    }

    /**
     * Normalize partial/stored optional Shopee program fees into canonical ordered items.
     *
     * @param  array<int, array<string, mixed>>|null  $raw
     * @return array<int, array{key: string, label: string, enabled: bool, rate: float}>
     */
    public static function normalizeProgramFees(?array $raw): array
    {
        $byKey = collect($raw ?? [])->keyBy('key');

        return array_map(
            static function (array $def) use ($byKey): array {
                $entry = $byKey->get($def['key'], []);
                $rate = max(0.0, round((float) ($entry['rate'] ?? 0), 4));
                $enabled = array_key_exists('enabled', $entry)
                    ? (bool) $entry['enabled']
                    : $rate > 0;

                return [
                    'key' => $def['key'],
                    'label' => $def['label'],
                    'enabled' => $enabled,
                    'rate' => $enabled ? $rate : 0.0,
                ];
            },
            self::PROGRAM_FEE_DEFINITIONS,
        );
    }

    protected function programFees(): Attribute
    {
        return Attribute::make(
            get: static function (mixed $value): array {
                $decoded = is_string($value) ? json_decode($value, true) : (is_array($value) ? $value : null);

                return self::normalizeProgramFees(is_array($decoded) ? $decoded : null);
            },
            set: static fn (mixed $value): string => json_encode(
                self::normalizeProgramFees(is_array($value) ? $value : null),
                JSON_THROW_ON_ERROR,
            ),
        );
    }

    public function shopeeShop(): BelongsTo
    {
        return $this->belongsTo(ShopeeShop::class);
    }

    public function totalPercentRate(): float
    {
        $base = (float) $this->commission_rate
            + (float) $this->service_fee_rate
            + (float) $this->transaction_fee_rate
            + (float) $this->ads_buffer_rate;

        foreach ($this->extra_fees ?? [] as $extra) {
            if (($extra['type'] ?? null) === 'percent') {
                $base += (float) ($extra['value'] ?? 0);
            }
        }

        return round($base, 4);
    }

    public function totalFixedFee(): float
    {
        $fixed = (float) $this->fixed_fee_per_order;

        foreach ($this->extra_fees ?? [] as $extra) {
            if (($extra['type'] ?? null) === 'fixed') {
                $fixed += (float) ($extra['value'] ?? 0);
            }
        }

        return round($fixed, 2);
    }
}
