<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('factory_production_machines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->string('machine_code', 64);
            $table->string('name', 180);
            $table->string('machine_type', 100)->nullable();
            $table->decimal('capacity_per_hour', 12, 2);
            $table->string('capacity_unit', 24)->default('pcs');
            $table->decimal('available_hours_per_day', 4, 2)->default(8);
            $table->string('status', 20)->default('active');
            $table->date('last_maintenance_at')->nullable();
            $table->date('next_maintenance_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'machine_code']);
            $table->index(['business_id', 'status', 'name']);
        });

        Schema::create('production_work_order_machine_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('work_order_id')->constrained('production_work_orders')->cascadeOnDelete();
            $table->foreignId('machine_id')->constrained('factory_production_machines')->restrictOnDelete();
            $table->timestamp('scheduled_start_at');
            $table->timestamp('scheduled_end_at');
            $table->decimal('planned_hours', 6, 2);
            $table->decimal('actual_hours', 6, 2)->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'scheduled_start_at', 'scheduled_end_at'], 'production_machine_schedule_idx');
            $table->index(['machine_id', 'scheduled_start_at', 'scheduled_end_at'], 'production_machine_overlap_idx');
            $table->index(['work_order_id', 'machine_id'], 'pwoma_work_order_machine_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_work_order_machine_assignments');
        Schema::dropIfExists('factory_production_machines');
    }
};
