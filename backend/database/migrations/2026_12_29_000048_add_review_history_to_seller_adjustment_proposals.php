<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seller_adjustment_proposals', function (Blueprint $table): void {
            $table->foreignId('reviewed_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            $table->text('review_note')->nullable()->after('reviewed_at');
        });

        Schema::create('seller_adjustment_proposal_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('proposal_id')->constrained('seller_adjustment_proposals')->cascadeOnDelete();
            $table->string('event_type', 30);
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->text('note')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['proposal_id', 'created_at'], 'seller_adjustment_events_timeline_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_adjustment_proposal_events');

        Schema::table('seller_adjustment_proposals', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['reviewed_at', 'review_note']);
        });
    }
};
