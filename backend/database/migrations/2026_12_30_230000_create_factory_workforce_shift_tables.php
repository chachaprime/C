<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('factory_workforce_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->string('employee_code', 64);
            $table->string('full_name', 180);
            $table->string('job_title', 120);
            $table->string('primary_skill', 120)->nullable();
            $table->string('status', 20)->default('active');
            $table->date('joined_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'employee_code']);
            $table->index(['business_id', 'status', 'full_name']);
        });

        Schema::create('factory_workforce_shifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('workforce_member_id')->constrained('factory_workforce_members')->cascadeOnDelete();
            $table->foreignId('work_order_id')->nullable()->constrained('production_work_orders')->nullOnDelete();
            $table->string('shift_name', 80)->default('Regular');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->unsignedSmallInteger('break_minutes')->default(0);
            $table->string('status', 20)->default('scheduled');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_id', 'starts_at', 'ends_at'], 'factory_workforce_shift_dates_idx');
            $table->index(['workforce_member_id', 'starts_at', 'ends_at'], 'factory_workforce_member_shift_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_workforce_shifts');
        Schema::dropIfExists('factory_workforce_members');
    }
};
