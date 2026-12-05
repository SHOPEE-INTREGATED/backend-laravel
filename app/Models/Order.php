<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'total_amount' => 'float',
            'order_created_at' => 'datetime',
            'order_paid_at' => 'datetime',
            'completed_at' => 'datetime',
            'escrow_synced_at' => 'datetime',
            'raw_payload' => 'array',
        ];
    }

    public function shopeeShop(): BelongsTo
    {
        return $this->belongsTo(ShopeeShop::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function financial(): HasOne
    {
        return $this->hasOne(OrderFinancial::class);
    }
}
