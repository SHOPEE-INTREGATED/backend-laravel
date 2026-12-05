<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shopee_shop_id')->constrained('shopee_shops')->cascadeOnDelete();
            $table->string('shopee_order_sn')->unique();
            $table->string('order_status', 40)->index();
            $table->string('internal_fulfillment_status', 40)->default('UNPROCESSED')->index();
            $table->string('buyer_username')->nullable();
            $table->string('recipient_name')->nullable();
            $table->string('shipping_carrier')->nullable();
            $table->string('tracking_number')->nullable();
            $table->decimal('total_amount', 15, 2)->default(0);
            $table->timestamp('order_created_at')->index();
            $table->timestamp('order_paid_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('escrow_synced_at')->nullable();
            $table->jsonb('raw_payload')->nullable();
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->unsignedBigInteger('shopee_item_id');
            $table->unsignedBigInteger('shopee_model_id')->default(0);
            $table->string('sku_snapshot')->nullable();
            $table->string('item_name_snapshot');
            $table->string('variant_name_snapshot')->nullable();
            $table->unsignedInteger('quantity');
            $table->decimal('original_price', 15, 2)->default(0);
            $table->decimal('selling_price', 15, 2)->default(0);
            $table->decimal('hpp_snapshot', 15, 2)->default(0);
            $table->decimal('packaging_cost_snapshot', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('order_financials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->cascadeOnDelete();
            $table->decimal('seller_gross_sales', 15, 2)->default(0);
            $table->decimal('escrow_amount', 15, 2)->default(0);
            $table->decimal('commission_fee', 15, 2)->default(0);
            $table->decimal('service_fee', 15, 2)->default(0);
            $table->decimal('seller_transaction_fee', 15, 2)->default(0);
            $table->decimal('campaign_fee', 15, 2)->default(0);
            $table->decimal('voucher_from_seller', 15, 2)->default(0);
            $table->decimal('seller_coin_cash_back', 15, 2)->default(0);
            $table->decimal('seller_discount', 15, 2)->default(0);
            $table->decimal('implicit_total_deduction', 15, 2)->default(0);
            $table->decimal('total_hpp', 15, 2)->default(0);
            $table->decimal('gross_profit', 15, 2)->default(0);
            $table->boolean('is_estimated')->default(true)->index();
            $table->jsonb('raw_escrow_payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_financials');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
