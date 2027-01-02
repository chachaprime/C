<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('distributor_sales_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('distributor_business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('sales_order_id')->unique()->constrained('distributor_sales_orders')->restrictOnDelete();
            $table->foreignId('city_id')->constrained()->restrictOnDelete();
            $table->foreignId('rider_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('tracking_code', 40)->unique();
            $table->string('status', 24)->default('assigned')->index();
            $table->timestamp('assigned_at');
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('in_transit_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('delivery_note')->nullable();
            $table->text('proof_note')->nullable();
            $table->timestamps();
            $table->index(['distributor_business_id', 'status', 'created_at'], 'dsd_business_status_created_idx');
            $table->index(['rider_id', 'status']);
        });

        Schema::create('distributor_sales_delivery_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_id')->constrained('distributor_sales_deliveries')->restrictOnDelete();
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->text('note')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['delivery_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distributor_sales_delivery_events');
        Schema::dropIfExists('distributor_sales_deliveries');
    }
};
