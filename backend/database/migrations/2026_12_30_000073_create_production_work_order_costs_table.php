<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('production_work_order_costs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('work_order_id')->constrained('production_work_orders')->cascadeOnDelete();
            $table->string('cost_category', 24);
            $table->string('description', 180);
            $table->decimal('amount', 14, 2);
            $table->char('currency_code', 3);
            $table->timestamp('incurred_at');
            $table->string('reference', 120)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_id', 'currency_code', 'incurred_at'], 'production_cost_business_currency_date');
            $table->index(['work_order_id', 'cost_category'], 'production_cost_order_category');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_work_order_costs');
    }
};
