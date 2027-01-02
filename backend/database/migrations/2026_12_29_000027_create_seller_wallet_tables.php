<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_wallet_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->char('currency_code', 3);
            $table->string('status', 16)->default('active');
            $table->timestamps();
            $table->unique(['business_id', 'currency_code'], 'seller_wallet_business_currency_unique');
            $table->index(['status', 'currency_code']);
        });

        Schema::create('seller_wallet_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('wallet_account_id')->constrained('seller_wallet_accounts')->restrictOnDelete();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('ledger_journal_id')->nullable()->constrained('payment_ledger_journals')->restrictOnDelete();
            $table->string('entry_type', 40);
            $table->string('direction', 6);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('source_type', 64);
            $table->unsignedBigInteger('source_id');
            $table->string('description', 255)->nullable();
            $table->timestamp('posted_at');
            $table->timestamps();

            $table->unique(['source_type', 'source_id'], 'seller_wallet_source_unique');
            $table->index(['wallet_account_id', 'posted_at'], 'seller_wallet_account_posted_idx');
            $table->index(['business_id', 'currency_code', 'posted_at'], 'seller_wallet_business_posted_idx');
            $table->index(['order_id', 'order_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_wallet_entries');
        Schema::dropIfExists('seller_wallet_accounts');
    }
};
