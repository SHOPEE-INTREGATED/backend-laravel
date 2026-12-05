<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderFinancial extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'seller_gross_sales' => 'float',
            'escrow_amount' => 'float',
            'commission_fee' => 'float',
            'service_fee' => 'float',
            'seller_transaction_fee' => 'float',
            'campaign_fee' => 'float',
            'voucher_from_seller' => 'float',
            'seller_coin_cash_back' => 'float',
            'seller_discount' => 'float',
            'implicit_total_deduction' => 'float',
            'total_hpp' => 'float',
            'gross_profit' => 'float',
            'is_estimated' => 'boolean',
            'raw_escrow_payload' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
