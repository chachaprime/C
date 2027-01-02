<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_webhook_events', function (Blueprint $table): void {
            $table->string('environment', 16)->default('sandbox')->after('merchant_account_ref');
        });

        Schema::table('payment_webhook_events', function (Blueprint $table): void {
            $table->dropUnique('payment_webhook_events_provider_account_event_unique');
            $table->unique(
                ['provider_code', 'merchant_account_ref', 'environment', 'provider_event_id'],
                'payment_webhook_events_provider_account_env_event_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('payment_webhook_events', function (Blueprint $table): void {
            $table->dropUnique('payment_webhook_events_provider_account_env_event_unique');
            $table->unique(
                ['provider_code', 'merchant_account_ref', 'provider_event_id'],
                'payment_webhook_events_provider_account_event_unique'
            );
            $table->dropColumn('environment');
        });
    }
};
