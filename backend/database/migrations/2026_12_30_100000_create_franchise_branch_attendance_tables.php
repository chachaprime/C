<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('franchise_branch_shifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained('franchise_branches')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('franchise_branch_staff')->cascadeOnDelete();
            $table->string('title', 120);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('timezone', 64)->default('UTC');
            $table->unsignedSmallInteger('grace_minutes')->default(5);
            $table->string('status', 20)->default('scheduled');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['branch_id', 'starts_at']);
            $table->index(['staff_id', 'starts_at', 'ends_at']);
        });

        Schema::create('franchise_branch_attendances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shift_id')->unique()->constrained('franchise_branch_shifts')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('franchise_branches')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('franchise_branch_staff')->cascadeOnDelete();
            $table->dateTime('checked_in_at')->nullable();
            $table->dateTime('checked_out_at')->nullable();
            $table->string('status', 20)->default('present');
            $table->unsignedInteger('late_minutes')->default(0);
            $table->unsignedInteger('worked_minutes')->nullable();
            $table->string('exception_code', 40)->nullable();
            $table->text('staff_note')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'checked_in_at']);
            $table->index(['staff_id', 'checked_in_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_branch_attendances');
        Schema::dropIfExists('franchise_branch_shifts');
    }
};
