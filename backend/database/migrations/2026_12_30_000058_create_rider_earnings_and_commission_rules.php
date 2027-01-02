<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('rider_commission_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('delivery_type', 24);
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('commission_amount_minor');
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['delivery_type', 'currency_code']);
        });

        Schema::create('rider_earning_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rider_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('delivery_assignment_id')->nullable()->unique()->constrained('delivery_assignments')->restrictOnDelete();
            $table->foreignId('distributor_sales_delivery_id')->nullable()->unique()->constrained('distributor_sales_deliveries')->restrictOnDelete();
            $table->string('delivery_type', 24);
            $table->string('entry_type', 16)->default('credit');
            $table->string('status', 16)->default('available')->index();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('reference', 80)->unique();
            $table->text('description')->nullable();
            $table->timestamp('earned_at');
            $table->timestamps();
            $table->index(['rider_id', 'currency_code', 'status', 'earned_at'], 'ree_rider_currency_status_earned_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rider_earning_entries');
        Schema::dropIfExists('rider_commission_rules');
    }
};
