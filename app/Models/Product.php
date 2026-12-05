<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'shopee_item_id' => 'integer',
            'category_id' => 'integer',
            'has_model' => 'boolean',
            'total_sold_shopee' => 'integer',
            'views' => 'integer',
            'likes' => 'integer',
            'rating_star' => 'float',
            'last_synced_at' => 'datetime',
            'raw_payload' => 'array',
        ];
    }

    public function shopeeShop(): BelongsTo
    {
        return $this->belongsTo(ShopeeShop::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }
}
