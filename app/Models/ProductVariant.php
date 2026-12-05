<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductVariant extends Model
{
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
        ];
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
}
