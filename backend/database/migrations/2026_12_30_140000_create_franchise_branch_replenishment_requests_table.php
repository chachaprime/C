<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('franchise_branch_replenishment_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained('franchise_branches')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained(table: 'product_variants', indexName: 'fbr_product_variant_fk')->nullOnDelete();
            $table->unsignedInteger('quantity');
            $table->string('reason', 500)->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('warehouse_transfer_id')->nullable()->constrained(table: 'warehouse_transfers', indexName: 'fbr_warehouse_transfer_fk')->nullOnDelete();
            $table->string('review_notes', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status', 'created_at'], 'franchise_replenishment_branch_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_branch_replenishment_requests');
    }
};
