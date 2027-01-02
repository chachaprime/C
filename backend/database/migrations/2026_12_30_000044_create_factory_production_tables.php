<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('production_materials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->string('material_code', 64);
            $table->string('name', 180);
            $table->string('unit', 24)->default('pcs');
            $table->unsignedInteger('reorder_level')->default(0);
            $table->unsignedInteger('on_hand_quantity')->default(0);
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->unique(['business_id', 'material_code']);
            $table->index(['business_id', 'status', 'name']);
        });

        Schema::create('production_work_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('work_order_number', 64)->unique();
            $table->unsignedInteger('planned_quantity');
            $table->unsignedInteger('completed_quantity')->default(0);
            $table->string('status', 24)->default('draft');
            $table->date('planned_start_at')->nullable();
            $table->date('planned_finish_at')->nullable();
            $table->text('production_notes')->nullable();
            $table->string('quality_status', 24)->default('not_inspected');
            $table->text('quality_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'status', 'planned_start_at']);
            $table->index(['product_id', 'status']);
        });

        Schema::create('production_work_order_materials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_order_id')->constrained('production_work_orders')->cascadeOnDelete();
            $table->foreignId('production_material_id')->constrained('production_materials')->restrictOnDelete();
            $table->unsignedInteger('required_quantity');
            $table->unsignedInteger('issued_quantity')->default(0);
            $table->timestamps();
            $table->unique(['work_order_id', 'production_material_id'], 'production_order_material_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_work_order_materials');
        Schema::dropIfExists('production_work_orders');
        Schema::dropIfExists('production_materials');
    }
};
