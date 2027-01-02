<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_provider_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_code', 64);
            $table->string('display_name', 120);
            $table->char('country_code', 2);
            $table->string('environment', 16)->default('sandbox');
            $table->string('merchant_account_ref', 128);
            $table->char('settlement_currency', 3);
            $table->json('presentment_currencies');
            $table->string('onboarding_status', 32)->default('candidate');
            $table->text('evidence_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->boolean('is_enabled')->default(false);
            $table->timestamps();

            $table->unique(
                ['provider_code', 'country_code', 'environment', 'merchant_account_ref'],
                'payment_provider_account_scope_unique'
            );
            $table->index(['country_code', 'environment', 'onboarding_status'], 'payment_provider_account_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_provider_accounts');
    }
};
