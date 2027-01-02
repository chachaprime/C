<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('rider_incentive_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('period_type', 16);
            $table->string('delivery_type', 24)->default('combined');
            $table->char('currency_code', 3);
            $table->unsignedInteger('min_deliveries');
            $table->unsignedSmallInteger('min_success_rate_basis_points')->default(0);
            $table->unsignedInteger('min_rating_count')->default(0);
            $table->unsignedTinyInteger('min_average_rating_tenths')->nullable();
            $table->unsignedBigInteger('bonus_amount_minor');
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['is_active', 'period_type', 'currency_code']);
        });

        Schema::create('rider_incentive_awards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rule_id')->constrained('rider_incentive_rules')->restrictOnDelete();
            $table->foreignId('rider_id')->constrained('users')->restrictOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->char('currency_code', 3);
            $table->unsignedInteger('assigned_count');
            $table->unsignedInteger('completed_count');
            $table->unsignedSmallInteger('success_rate_basis_points');
            $table->unsignedInteger('published_rating_count')->default(0);
            $table->unsignedTinyInteger('average_rating_tenths')->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 16)->default('pending')->index();
            $table->json('metrics_snapshot')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->foreignId('earning_entry_id')->nullable()->unique()->constrained('rider_earning_entries')->nullOnDelete();
            $table->timestamps();
            $table->unique(['rule_id', 'rider_id', 'period_start', 'currency_code'], 'rider_incentive_award_period_unique');
            $table->index(['rider_id', 'status', 'period_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rider_incentive_awards');
        Schema::dropIfExists('rider_incentive_rules');
    }
};
