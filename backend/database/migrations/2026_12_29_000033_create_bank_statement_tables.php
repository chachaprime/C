<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statement_batches', function (Blueprint $table): void {
            $table->id();
            $table->string('bank_name', 120);
            $table->string('bank_account_ref', 128);
            $table->char('currency_code', 3);
            $table->string('original_filename', 191);
            $table->char('file_sha256', 64);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('matched_count')->default(0);
            $table->unsignedInteger('review_count')->default(0);
            $table->timestamps();
            $table->unique(['bank_account_ref', 'file_sha256'], 'bank_statement_file_unique');
            $table->index(['currency_code', 'created_at'], 'bank_statement_currency_date_idx');
        });

        Schema::create('bank_statement_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id')->constrained('bank_statement_batches')->cascadeOnDelete();
            $table->foreignId('provider_settlement_batch_id')->nullable()->constrained('provider_settlement_batches')->restrictOnDelete();
            $table->string('bank_transaction_reference', 191);
            $table->string('settlement_reference', 191);
            $table->unsignedBigInteger('credit_amount_minor');
            $table->char('currency_code', 3);
            $table->timestamp('value_date')->nullable();
            $table->string('reconciliation_status', 32);
            $table->json('issues')->nullable();
            $table->timestamps();
            $table->unique(['batch_id', 'bank_transaction_reference'], 'bank_statement_batch_transaction_unique');
            $table->index(['settlement_reference', 'currency_code'], 'bank_statement_settlement_ref_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_rows');
        Schema::dropIfExists('bank_statement_batches');
    }
};
