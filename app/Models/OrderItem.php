<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'shopee_item_id' => 'integer',
            'shopee_model_id' => 'integer',
            'quantity' => 'integer',
            'original_price' => 'float',
            'selling_price' => 'float',
            'hpp_snapshot' => 'float',
            'packaging_cost_snapshot' => 'float',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function lineHppTotal(): float
    {
        return round(((float) $this->hpp_snapshot + (float) $this->packaging_cost_snapshot) * (int) $this->quantity, 2);
    }
}
