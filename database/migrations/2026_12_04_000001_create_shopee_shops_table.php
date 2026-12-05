<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shopee_shops', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id')->unique();
            $table->string('shop_name');
            $table->string('region', 10)->default('ID');
            $table->string('status', 30)->default('connected');
            $table->boolean('is_sandbox')->default(true);
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('refresh_token_expires_at')->nullable();
            $table->timestamp('auth_expires_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->jsonb('raw_shop_info')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopee_shops');
    }
};
