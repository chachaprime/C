<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('distributor_retailer_recovery_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('distributor_business_id')->constrained(table: 'businesses', indexName: 'drra_business_fk')->restrictOnDelete();
            $table->foreignId('retailer_link_id')->constrained(table: 'distributor_retailers', indexName: 'drra_retailer_fk')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('activity_type', 32);
            $table->string('status', 24)->default('open');
            $table->string('subject', 160);
            $table->text('details')->nullable();
            $table->timestamp('contacted_at')->nullable();
            $table->timestamp('next_action_at')->nullable();
            $table->unsignedBigInteger('promised_amount_minor')->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->date('promised_payment_date')->nullable();
            $table->string('outcome', 32)->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['distributor_business_id', 'status', 'next_action_at'], 'dist_recovery_due_idx');
            $table->index(['retailer_link_id', 'created_at'], 'dist_recovery_retailer_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distributor_retailer_recovery_activities');
    }
};
