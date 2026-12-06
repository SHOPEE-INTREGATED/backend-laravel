<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table): void {
            if (! Schema::hasColumn('product_variants', 'shopee_fee_schema')) {
                $table->jsonb('shopee_fee_schema')->nullable()->after('fee_config_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table): void {
            if (Schema::hasColumn('product_variants', 'shopee_fee_schema')) {
                $table->dropColumn('shopee_fee_schema');
            }
        });
    }
};
