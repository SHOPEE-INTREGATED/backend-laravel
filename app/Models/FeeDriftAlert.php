<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeeDriftAlert extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'configured_rate' => 'float',
            'observed_rate' => 'float',
            'configured_fixed_fee' => 'float',
            'observed_fixed_fee' => 'float',
            'sample_order_count' => 'integer',
            'detected_at' => 'datetime',
            'resolved_at' => 'datetime',
            'details' => 'array',
        ];
    }

    public function shopeeShop(): BelongsTo
    {
        return $this->belongsTo(ShopeeShop::class);
    }

    public function feeConfig(): BelongsTo
    {
        return $this->belongsTo(ShopFeeConfig::class, 'shop_fee_config_id');
    }
}
