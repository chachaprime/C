<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('factory_dispatches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('batch_id')->constrained('factory_production_batches')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('dispatch_number', 80);
            $table->unsignedInteger('quantity');
            $table->string('carrier', 120);
            $table->string('tracking_number', 120)->nullable();
            $table->string('destination_name', 160);
            $table->text('destination_address');
            $table->string('destination_country', 100);
            $table->string('status', 24)->default('packed');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'dispatch_number']);
            $table->unique(['business_id', 'tracking_number']);
            $table->index(['business_id', 'status', 'created_at']);
            $table->index(['batch_id', 'status']);
        });

        Schema::create('factory_dispatch_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dispatch_id')->constrained('factory_dispatches')->cascadeOnDelete();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 24);
            $table->string('location', 160)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->index(['dispatch_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_dispatch_events');
        Schema::dropIfExists('factory_dispatches');
    }
};