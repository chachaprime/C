<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('distributor_sales_targets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('distributor_business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('territory_id')->nullable()->constrained('distributor_territories')->restrictOnDelete();
            $table->foreignId('retailer_link_id')->nullable()->constrained('distributor_retailers')->restrictOnDelete();
            $table->string('target_name', 140);
            $table->string('period_type', 20);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('revenue_target_minor')->default(0);
            $table->unsignedInteger('orders_target')->default(0);
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['distributor_business_id', 'status', 'starts_on', 'ends_on'], 'dst_business_status_dates_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distributor_sales_targets');
    }
};
