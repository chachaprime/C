<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('franchise_branch_payroll_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained('franchise_branches')->cascadeOnDelete();
            $table->date('period_from');
            $table->date('period_to');
            $table->string('status', 20)->default('prepared');
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->unsignedInteger('staff_count')->default(0);
            $table->unsignedInteger('completed_shifts')->default(0);
            $table->unsignedBigInteger('worked_minutes')->default(0);
            $table->timestamps();
            $table->unique(['branch_id', 'period_from', 'period_to'], 'franchise_payroll_branch_period_unique');
            $table->index(['branch_id', 'period_from']);
        });

        Schema::create('franchise_branch_payroll_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payroll_run_id')->constrained('franchise_branch_payroll_runs')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('franchise_branch_staff')->cascadeOnDelete();
            $table->string('staff_name', 160);
            $table->string('staff_email')->nullable();
            $table->string('role_code', 80);
            $table->unsignedInteger('completed_shifts')->default(0);
            $table->unsignedBigInteger('worked_minutes')->default(0);
            $table->unsignedInteger('late_minutes')->default(0);
            $table->unsignedInteger('late_arrivals')->default(0);
            $table->unsignedInteger('early_check_outs')->default(0);
            $table->timestamps();
            $table->unique(['payroll_run_id', 'staff_id'], 'franchise_payroll_run_staff_unique');
            $table->index(['staff_id', 'payroll_run_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_branch_payroll_lines');
        Schema::dropIfExists('franchise_branch_payroll_runs');
    }
};
