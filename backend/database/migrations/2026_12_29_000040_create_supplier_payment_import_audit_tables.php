<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('supplier_payment_imports', function (Blueprint $table): void {
            $table->id();
            $table->string('bank_account_ref', 128);
            $table->char('statement_file_sha256', 64)->unique();
            $table->unsignedInteger('row_count');
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('imported_at');
            $table->timestamps();
        });

        Schema::create('supplier_payment_import_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_payment_import_id')->constrained()->restrictOnDelete();
            $table->string('supplier_code', 40);
            $table->string('invoice_number', 120);
            $table->string('bank_transaction_reference', 191);
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->date('value_date')->nullable();
            $table->string('status', 24)->default('review_required');
            $table->json('issues')->nullable();
            $table->foreignId('supplier_invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_invoice_payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->index(['supplier_payment_import_id', 'status'], 'spi_rows_import_status_idx');
            $table->index(['bank_transaction_reference', 'status'], 'spi_rows_bank_ref_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_payment_import_rows');
        Schema::dropIfExists('supplier_payment_imports');
    }
};
