<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductVariant extends Model
{
    public const LOW_STOCK_THRESHOLD = 5;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'shopee_model_id' => 'integer',
            'original_price' => 'float',
            'current_price' => 'float',
            'stock' => 'integer',
            'hpp_amount' => 'float',
            'packaging_cost' => 'float',
            'target_margin_percent' => 'float',
            'shopee_fee_schema' => 'array',
        ];
    }

    /**
     * Resolve an effective ShopFeeConfig instance from this variant's saved schema (or zeroed defaults).
     */
    public function resolveShopeeFeeConfig(): ShopFeeConfig
    {
        $schema = $this->shopee_fee_schema;

        if (! is_array($schema)) {
            return new ShopFeeConfig([
                'commission_rate' => 0.0,
                'service_fee_rate' => 0.0,
                'transaction_fee_rate' => 0.0,
                'ads_buffer_rate' => 0.0,
                'fixed_fee_per_order' => 0.0,
                'extra_fees' => [],
                'program_fees' => ShopFeeConfig::defaultProgramFees(),
            ]);
        }

        $normalized = ShopFeeConfig::buildNormalizedSchema([
            'commission_rate' => $schema['commission_rate'] ?? 0,
            'fixed_fee_per_order' => $schema['fixed_fee_per_order'] ?? 0,
            'program_fees' => $schema['program_fees'] ?? [],
        ]);

        return new ShopFeeConfig($normalized);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function feeConfig(): BelongsTo
    {
        return $this->belongsTo(ShopFeeConfig::class, 'fee_config_id');
    }

    public function hppHistories(): HasMany
    {
        return $this->hasMany(HppHistory::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function totalUnitHpp(): float
    {
        return round((float) $this->hpp_amount + (float) $this->packaging_cost, 2);
    }

    /** Compute capital tied up in stock based on base HPP cost per unit. */
    public function trappedCapital(): float
    {
        return round((float) $this->stock * (float) $this->hpp_amount, 2);
    }
}
