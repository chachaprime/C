<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('distributor_retailer_bank_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('receipt_id')->constrained('distributor_retailer_payment_receipts')->restrictOnDelete();
            $table->foreignId('bank_statement_row_id')->constrained(table: 'bank_statement_rows', indexName: 'drbr_bank_statement_row_fk')->restrictOnDelete();
            $table->foreignId('matched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference_match_field', 32);
            $table->unsignedBigInteger('matched_amount_minor');
            $table->char('currency_code', 3);
            $table->timestamp('matched_at');
            $table->timestamps();
            $table->unique('receipt_id', 'dist_retailer_bank_receipt_unique');
            $table->unique('bank_statement_row_id', 'dist_retailer_bank_row_unique');
            $table->index(['currency_code', 'matched_at'], 'dist_retailer_bank_currency_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distributor_retailer_bank_reconciliations');
    }
};
