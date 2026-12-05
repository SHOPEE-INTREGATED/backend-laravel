<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_drift_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shopee_shop_id')->constrained('shopee_shops')->cascadeOnDelete();
            $table->foreignId('shop_fee_config_id')->nullable()->constrained('shop_fee_configs')->nullOnDelete();
            $table->decimal('configured_rate', 8, 4);
            $table->decimal('observed_rate', 8, 4);
            $table->decimal('configured_fixed_fee', 15, 2)->default(0);
            $table->decimal('observed_fixed_fee', 15, 2)->default(0);
            $table->unsignedInteger('sample_order_count')->default(0);
            $table->string('status', 20)->default('pending')->index();
            $table->timestamp('detected_at');
            $table->timestamp('resolved_at')->nullable();
            $table->jsonb('details')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_drift_alerts');
    }
};
