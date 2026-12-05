<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shopee_shop_id')->nullable()->index();
            $table->unsignedInteger('event_code')->index();
            $table->string('event_name')->nullable();
            $table->string('order_sn')->nullable()->index();
            $table->jsonb('payload');
            $table->string('signature')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->text('error_message')->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sync_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shopee_shop_id')->nullable()->constrained('shopee_shops')->nullOnDelete();
            $table->string('sync_type', 40)->index();
            $table->string('status', 20)->index();
            $table->unsignedInteger('records_synced')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->jsonb('meta')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_logs');
        Schema::dropIfExists('webhook_events');
    }
};
