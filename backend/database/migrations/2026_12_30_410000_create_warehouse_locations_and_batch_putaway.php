<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_locations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->string('code', 60);
            $table->string('zone', 80)->nullable();
            $table->string('aisle', 40)->nullable();
            $table->string('rack', 40)->nullable();
            $table->string('shelf', 40)->nullable();
            $table->string('bin', 40)->nullable();
            $table->unsignedInteger('capacity_units')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->unique(['warehouse_id', 'code']);
            $table->index(['business_id', 'warehouse_id', 'is_active']);
        });

        Schema::table('warehouse_stock_batches', function (Blueprint $table): void {
            $table->foreignId('warehouse_location_id')->nullable()->after('warehouse_id')
                ->constrained('warehouse_locations')->nullOnDelete();
            $table->index(['warehouse_location_id', 'quantity_remaining'], 'warehouse_batch_location_qty_idx');
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            Schema::table('warehouse_stock_batches', function (Blueprint $table): void {
                // MySQL needs a replacement index before the composite index supporting
                // this FK can be removed.
                $table->index('warehouse_location_id', 'warehouse_batch_location_fk_idx');
                $table->dropIndex('warehouse_batch_location_qty_idx');
                $table->dropForeign('warehouse_stock_batches_warehouse_location_id_foreign');
                $table->dropIndex('warehouse_batch_location_fk_idx');
                $table->dropColumn('warehouse_location_id');
            });
        } else {
            Schema::table('warehouse_stock_batches', function (Blueprint $table): void {
                // SQLite rebuilds the table when dropping a constrained column.
                $table->dropIndex('warehouse_batch_location_qty_idx');
                $table->dropConstrainedForeignId('warehouse_location_id');
            });
        }
        Schema::dropIfExists('warehouse_locations');
    }
};
