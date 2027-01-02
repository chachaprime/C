<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('supplier_quality_claims', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_purchase_return_id')->nullable()->constrained('supplier_purchase_returns')->nullOnDelete();
            $table->string('claim_number', 80)->unique();
            $table->string('claim_type', 30);
            $table->string('severity', 20);
            $table->unsignedInteger('quantity_affected');
            $table->string('batch_number', 100)->nullable();
            $table->text('description');
            $table->text('evidence_reference')->nullable();
            $table->string('requested_resolution', 30);
            $table->string('status', 24)->default('pending_review');
            $table->string('approved_resolution', 30)->nullable();
            $table->string('supplier_case_reference', 120)->nullable();
            $table->string('supplier_credit_note_number', 120)->nullable();
            $table->text('review_note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'status', 'created_at']);
            $table->index(['supplier_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_quality_claims');
    }
};
