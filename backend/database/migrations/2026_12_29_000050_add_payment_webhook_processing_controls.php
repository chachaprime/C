<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_webhook_events', function (Blueprint $table): void {
            $table->unsignedSmallInteger('processing_attempts')->default(0)->after('processing_state');
            $table->timestamp('last_attempt_at')->nullable()->after('processed_at');
            $table->timestamp('available_at')->nullable()->after('last_attempt_at');
        });
    }

    public function down(): void
    {
        Schema::table('payment_webhook_events', function (Blueprint $table): void {
            $table->dropColumn(['processing_attempts', 'last_attempt_at', 'available_at']);
        });
    }
};
