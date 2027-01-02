<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('rider_payout_settings', function (Blueprint $table): void {
            $table->id();
            $table->char('currency_code', 3)->unique();
            $table->unsignedBigInteger('minimum_amount_minor');
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('rider_payout_methods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rider_id')->constrained('users')->restrictOnDelete();
            $table->char('currency_code', 3);
            $table->string('method', 32);
            $table->string('beneficiary_name', 160);
            $table->text('destination_reference');
            $table->string('destination_hint', 80);
            $table->string('status', 16)->default('pending')->index();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->index(['rider_id', 'currency_code', 'status']);
        });

        Schema::create('rider_payout_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('payout_number', 40)->unique();
            $table->foreignId('rider_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('payout_method_id')->constrained('rider_payout_methods')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('status', 20)->default('requested')->index();
            $table->string('idempotency_key', 128);
            $table->string('method_snapshot', 32);
            $table->text('destination_snapshot');
            $table->string('destination_hint', 80);
            $table->text('reason')->nullable();
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('transfer_reference', 191)->nullable()->unique();
            $table->timestamp('requested_at');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['rider_id', 'idempotency_key'], 'rider_payout_idempotency_unique');
            $table->index(['rider_id', 'currency_code', 'status', 'requested_at'], 'rider_payout_rider_status_idx');
        });

        Schema::create('rider_payout_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payout_request_id')->constrained('rider_payout_requests')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 40);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['payout_request_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rider_payout_events');
        Schema::dropIfExists('rider_payout_requests');
        Schema::dropIfExists('rider_payout_methods');
        Schema::dropIfExists('rider_payout_settings');
    }
};
