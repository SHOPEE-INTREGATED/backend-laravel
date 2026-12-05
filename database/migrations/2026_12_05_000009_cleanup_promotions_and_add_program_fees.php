<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('promotion_items');
        Schema::dropIfExists('promotions');

        Schema::table('products', function (Blueprint $table): void {
            if (Schema::hasColumn('products', 'is_promo_locked')) {
                $table->dropColumn('is_promo_locked');
            }
        });

        Schema::table('product_variants', function (Blueprint $table): void {
            if (Schema::hasColumn('product_variants', 'is_promo_locked')) {
                $table->dropColumn('is_promo_locked');
            }
        });

        Schema::table('shop_fee_configs', function (Blueprint $table): void {
            if (! Schema::hasColumn('shop_fee_configs', 'program_fees')) {
                $table->jsonb('program_fees')->nullable()->after('extra_fees');
            }
        });
    }

    public function down(): void
    {
        Schema::table('shop_fee_configs', function (Blueprint $table): void {
            if (Schema::hasColumn('shop_fee_configs', 'program_fees')) {
                $table->dropColumn('program_fees');
            }
        });

        Schema::table('products', function (Blueprint $table): void {
            if (! Schema::hasColumn('products', 'is_promo_locked')) {
                $table->boolean('is_promo_locked')->default(false);
            }
        });

        Schema::table('product_variants', function (Blueprint $table): void {
            if (! Schema::hasColumn('product_variants', 'is_promo_locked')) {
                $table->boolean('is_promo_locked')->default(false);
            }
        });

        Schema::create('promotions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shopee_shop_id')->constrained('shopee_shops')->cascadeOnDelete();
            $table->unsignedBigInteger('shopee_discount_id');
            $table->string('title');
            $table->string('status', 30)->default('ongoing')->index();
            $table->timestamp('start_time');
            $table->timestamp('end_time');
            $table->jsonb('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['shopee_shop_id', 'shopee_discount_id']);
        });

        Schema::create('promotion_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promotion_id')->constrained('promotions')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->unsignedBigInteger('shopee_item_id');
            $table->unsignedBigInteger('shopee_model_id')->default(0);
            $table->decimal('promo_price', 15, 2);
            $table->unsignedInteger('purchase_limit')->nullable();
            $table->decimal('estimated_net_profit', 15, 2)->nullable();
            $table->boolean('is_below_hpp')->default(false)->index();
            $table->timestamps();
        });
    }
};
