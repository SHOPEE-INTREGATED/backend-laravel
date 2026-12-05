<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shopee_shop_id')->constrained('shopee_shops')->cascadeOnDelete();
            $table->unsignedBigInteger('shopee_item_id');
            $table->string('item_name');
            $table->string('item_sku')->nullable()->index();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->text('image_url')->nullable();
            $table->string('status', 30)->default('NORMAL')->index();
            $table->boolean('has_model')->default(false);
            $table->unsignedInteger('total_sold_shopee')->default(0);
            $table->unsignedInteger('views')->default(0);
            $table->unsignedInteger('likes')->default(0);
            $table->decimal('rating_star', 3, 2)->nullable();
            $table->boolean('is_promo_locked')->default(false);
            $table->timestamp('last_synced_at')->nullable();
            $table->jsonb('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['shopee_shop_id', 'shopee_item_id']);
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->unsignedBigInteger('shopee_model_id')->default(0);
            $table->string('sku')->nullable()->index();
            $table->string('variant_name')->default('Default');
            $table->decimal('original_price', 15, 2)->default(0);
            $table->decimal('current_price', 15, 2)->default(0);
            $table->integer('stock')->default(0);
            $table->decimal('hpp_amount', 15, 2)->default(0);
            $table->decimal('packaging_cost', 15, 2)->default(0);
            $table->decimal('target_margin_percent', 8, 4)->default(20);
            $table->foreignId('fee_config_id')->nullable()->constrained('shop_fee_configs')->nullOnDelete();
            $table->boolean('is_promo_locked')->default(false);
            $table->timestamps();

            $table->unique(['product_id', 'shopee_model_id']);
        });

        Schema::create('hpp_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->decimal('old_hpp', 15, 2)->default(0);
            $table->decimal('new_hpp', 15, 2)->default(0);
            $table->decimal('old_packaging_cost', 15, 2)->default(0);
            $table->decimal('new_packaging_cost', 15, 2)->default(0);
            $table->string('note')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hpp_histories');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('products');
    }
};
