<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopee_shops', function (Blueprint $table): void {
            $table->text('shopee_logo_url')->nullable()->after('brand_logo');
        });
    }

    public function down(): void
    {
        Schema::table('shopee_shops', function (Blueprint $table): void {
            $table->dropColumn('shopee_logo_url');
        });
    }
};
