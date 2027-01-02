<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_stocks', function (Blueprint $table): void {
            $table->unsignedInteger('reorder_level')->default(0)->after('quantity');
        });

        Schema::table('warehouse_variant_stocks', function (Blueprint $table): void {
            $table->unsignedInteger('reorder_level')->default(0)->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_variant_stocks', function (Blueprint $table): void {
            $table->dropColumn('reorder_level');
        });

        Schema::table('warehouse_stocks', function (Blueprint $table): void {
            $table->dropColumn('reorder_level');
        });
    }
};
