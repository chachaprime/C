<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('factory_workforce_attendance', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('workforce_member_id')->constrained('factory_workforce_members')->cascadeOnDelete();
            $table->date('attendance_date');
            $table->timestamp('check_in_at')->nullable();
            $table->timestamp('check_out_at')->nullable();
            $table->string('status', 20)->default('present');
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workforce_member_id', 'attendance_date'], 'factory_attendance_member_date_unique');
            $table->index(['business_id', 'attendance_date', 'status'], 'factory_attendance_date_status_idx');
        });

        Schema::create('factory_workforce_leave_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('workforce_member_id')->constrained('factory_workforce_members')->cascadeOnDelete();
            $table->string('leave_type', 40);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->text('reason');
            $table->string('status', 20)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'status', 'starts_on', 'ends_on'], 'factory_leave_business_dates_idx');
            $table->index(['workforce_member_id', 'status', 'starts_on', 'ends_on'], 'factory_leave_member_dates_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_workforce_leave_requests');
        Schema::dropIfExists('factory_workforce_attendance');
    }
};
