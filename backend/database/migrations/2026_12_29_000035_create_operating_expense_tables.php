<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operating_expenses', function (Blueprint $table): void {
            $table->id();
            $table->string('category', 48);
            $table->string('description', 500);
            $table->string('vendor_name', 160)->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('reference', 120)->nullable();
            $table->string('status', 24)->default('pending_review');
            $table->date('expense_date');
            $table->date('paid_at')->nullable();
            $table->string('payment_reference', 160)->nullable();
            $table->text('evidence_note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('paid_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'currency_code', 'expense_date']);
            $table->index(['category', 'expense_date']);
        });

        Schema::create('operating_expense_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('expense_id')->constrained('operating_expenses')->restrictOnDelete();
            $table->string('event_type', 32);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->text('note')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['expense_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operating_expense_events');
        Schema::dropIfExists('operating_expenses');
    }
};
