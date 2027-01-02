<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('factory_production_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_order_id')->constrained('production_work_orders')->cascadeOnDelete();
            $table->string('batch_code', 80);
            $table->unsignedInteger('quantity');
            $table->date('manufactured_at');
            $table->string('status', 24)->default('quarantined');
            $table->json('material_traceability')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'batch_code']);
            $table->index(['business_id', 'manufactured_at']);
            $table->index(['work_order_id', 'status']);
        });

        Schema::create('factory_quality_certificates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('batch_id')->unique()->constrained('factory_production_batches')->cascadeOnDelete();
            $table->string('certificate_number', 80)->unique();
            $table->foreignId('issued_by')->constrained('users')->restrictOnDelete();
            $table->date('issued_at');
            $table->string('inspection_result', 24);
            $table->json('inspection_summary')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'issued_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_quality_certificates');
        Schema::dropIfExists('factory_production_batches');
    }
};
