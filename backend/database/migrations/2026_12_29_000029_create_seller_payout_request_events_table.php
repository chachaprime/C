<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_payout_request_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payout_request_id')->constrained('seller_payout_requests')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 40);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->text('note')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['payout_request_id', 'created_at'], 'seller_payout_events_request_created_idx');
            $table->index(['event_type', 'created_at'], 'seller_payout_events_type_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_payout_request_events');
    }
};
