<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('warehouse_return_inspections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('original_dispatch_movement_id')->constrained(table: 'warehouse_movements', indexName: 'wri_dispatch_movement_fk')->restrictOnDelete();
            $table->foreignId('return_movement_id')->nullable()->constrained('warehouse_movements')->nullOnDelete();
            $table->string('return_reference', 120);
            $table->unsignedInteger('quantity');
            $table->string('reason', 500);
            $table->string('status', 20)->default('pending');
            $table->string('condition', 30)->nullable();
            $table->text('review_notes')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'return_reference'], 'warehouse_return_inspection_reference_unique');
            $table->index(['original_dispatch_movement_id', 'status'], 'wri_dispatch_status_idx');
            $table->index(['warehouse_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_return_inspections');
    }
};
