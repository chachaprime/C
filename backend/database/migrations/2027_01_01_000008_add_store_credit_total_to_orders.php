<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'store_credit_total')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->decimal('store_credit_total', 12, 2)->default(0)->after('discount_total');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'store_credit_total')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('store_credit_total'));
        }
    }
};
