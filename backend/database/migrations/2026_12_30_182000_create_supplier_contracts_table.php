<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('supplier_contracts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('contract_number', 100)->unique();
            $table->string('title', 180);
            $table->string('status', 24)->default('draft');
            $table->char('currency_code', 3);
            $table->string('payment_terms', 180);
            $table->text('delivery_commitments');
            $table->date('effective_from');
            $table->date('effective_until');
            $table->unsignedSmallInteger('notice_days')->default(30);
            $table->string('document_reference', 500)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('terminated_at')->nullable();
            $table->text('approval_note')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'status', 'effective_until']);
            $table->index(['supplier_id', 'effective_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_contracts');
    }
};
