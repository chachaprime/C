<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('inventory_dispatch_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('return_movement_id')->unique()->constrained('warehouse_movements')->restrictOnDelete();
            $table->foreignId('original_dispatch_movement_id')->constrained('warehouse_movements')->restrictOnDelete();
            $table->string('return_reference', 120);
            $table->unsignedInteger('quantity_returned');
            $table->unsignedInteger('costed_quantity')->default(0);
            $table->unsignedInteger('uncosted_quantity')->default(0);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'return_reference'], 'inventory_dispatch_return_reference_unique');
            $table->index(['original_dispatch_movement_id', 'created_at'], 'idr_dispatch_created_idx');
        });

        Schema::create('inventory_dispatch_return_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_dispatch_return_id')->constrained(table: 'inventory_dispatch_returns', indexName: 'idr_items_return_fk')->restrictOnDelete();
            $table->foreignId('inventory_cost_layer_id')->constrained('inventory_cost_layers')->restrictOnDelete();
            $table->unsignedInteger('quantity_returned');
            $table->unsignedBigInteger('unit_cost_minor');
            $table->unsignedBigInteger('total_cost_minor');
            $table->char('currency_code', 3);
            $table->timestamps();
            $table->unique(['inventory_dispatch_return_id', 'inventory_cost_layer_id'], 'inventory_dispatch_return_layer_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_dispatch_return_items');
        Schema::dropIfExists('inventory_dispatch_returns');
    }
};
