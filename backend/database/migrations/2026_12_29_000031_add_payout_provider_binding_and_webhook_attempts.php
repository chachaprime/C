<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seller_payout_requests', function (Blueprint $table): void {
            $table->string('provider_code', 64)->nullable()->after('provider_reference');
            $table->string('merchant_account_ref', 128)->nullable()->after('provider_code');
            $table->string('provider_environment', 16)->nullable()->after('merchant_account_ref');
        });

        Schema::table('seller_payout_webhook_events', function (Blueprint $table): void {
            $table->unsignedSmallInteger('processing_attempts')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('seller_payout_webhook_events', function (Blueprint $table): void {
            $table->dropColumn(['processing_attempts', 'last_attempt_at']);
        });

        Schema::table('seller_payout_requests', function (Blueprint $table): void {
            $table->dropColumn(['provider_code', 'merchant_account_ref', 'provider_environment']);
        });
    }
};
