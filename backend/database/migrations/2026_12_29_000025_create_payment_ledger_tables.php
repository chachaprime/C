<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_ledger_journals', function (Blueprint $table): void {
            $table->id();
            $table->string('journal_number', 64)->unique();
            $table->string('source_type', 64);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('payment_attempt_id')->nullable()->constrained('payment_attempts')->restrictOnDelete();
            $table->string('provider_code', 64)->nullable();
            $table->string('merchant_account_ref', 128)->nullable();
            $table->string('provider_reference', 191)->nullable();
            $table->char('currency_code', 3);
            $table->timestamp('effective_at');
            $table->timestamp('recorded_at');
            $table->string('status', 16)->default('posted');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['source_type', 'source_id'], 'payment_ledger_source_unique');
            $table->index(['order_id', 'currency_code'], 'payment_ledger_order_currency_idx');
            $table->index(['provider_code', 'merchant_account_ref', 'provider_reference'], 'payment_ledger_provider_ref_idx');
        });

        Schema::create('payment_ledger_postings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('journal_id')->constrained('payment_ledger_journals')->restrictOnDelete();
            $table->string('account_code', 64);
            $table->string('direction', 6);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->timestamp('created_at');

            $table->index(['journal_id', 'account_code'], 'payment_ledger_posting_account_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_ledger_postings');
        Schema::dropIfExists('payment_ledger_journals');
    }
};
