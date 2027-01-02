<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->foreignId('business_id')->nullable()->after('product_id')->constrained()->restrictOnDelete();
            $table->index(['business_id', 'order_id']);
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            Schema::table('order_items', function (Blueprint $table): void {
                // Keep the FK indexed while replacing the composite lookup index.
                $table->index('business_id', 'order_items_business_fk_idx');
                $table->dropIndex(['business_id', 'order_id']);
                $table->dropForeign('order_items_business_id_foreign');
                $table->dropIndex('order_items_business_fk_idx');
                $table->dropColumn('business_id');
            });
        } else {
            Schema::table('order_items', function (Blueprint $table): void {
                $table->dropIndex(['business_id', 'order_id']);
                $table->dropConstrainedForeignId('business_id');
            });
        }
    }
};
