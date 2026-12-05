<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_fee_configs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shopee_shop_id')->nullable()->constrained('shopee_shops')->cascadeOnDelete();
            $table->string('name');
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->decimal('commission_rate', 8, 4)->default(0);
            $table->decimal('service_fee_rate', 8, 4)->default(0);
            $table->decimal('transaction_fee_rate', 8, 4)->default(0);
            $table->decimal('ads_buffer_rate', 8, 4)->default(0);
            $table->decimal('fixed_fee_per_order', 15, 2)->default(0);
            $table->jsonb('extra_fees')->nullable();
            $table->date('effective_from')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_fee_configs');
    }
};
