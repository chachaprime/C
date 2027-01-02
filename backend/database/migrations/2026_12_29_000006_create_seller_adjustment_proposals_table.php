<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_adjustment_proposals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->string('adjustment_type', 30);
            $table->string('direction', 10);
            $table->decimal('amount', 14, 2);
            $table->char('currency_code', 3);
            $table->string('reference', 120)->nullable();
            $table->text('reason');
            $table->string('status', 30)->default('pending_review');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_id', 'status', 'created_at'], 'seller_adjustment_review_idx');
            $table->index(['currency_code', 'adjustment_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_adjustment_proposals');
    }
};
