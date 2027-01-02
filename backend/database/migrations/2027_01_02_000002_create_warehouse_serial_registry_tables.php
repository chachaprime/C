<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_serial_units', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('warehouse_stock_batch_id')->nullable()->constrained('warehouse_stock_batches')->nullOnDelete();
            $table->string('serial_number', 160);
            $table->string('status', 24)->default('in_stock');
            $table->foreignId('last_movement_id')->nullable()->constrained('warehouse_movements')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'serial_number'], 'warehouse_serial_business_number_uq');
            $table->index(['business_id', 'product_id', 'product_variant_id', 'warehouse_id', 'status'], 'warehouse_serial_inventory_idx');
        });

        Schema::create('warehouse_serial_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('serial_unit_id')->constrained('warehouse_serial_units')->cascadeOnDelete();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('warehouse_movement_id')->nullable()->constrained('warehouse_movements')->nullOnDelete();
            $table->string('event_type', 32);
            $table->foreignId('from_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->foreignId('to_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->string('reference', 120)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'event_type', 'created_at'], 'warehouse_serial_event_audit_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_serial_events');
        Schema::dropIfExists('warehouse_serial_units');
    }
};
