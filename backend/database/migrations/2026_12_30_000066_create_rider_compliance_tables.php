<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rider_insurance_policies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $table->string('insurer', 160);
            $table->string('policy_number', 120);
            $table->text('coverage_description')->nullable();
            $table->string('document_reference', 500)->nullable();
            $table->date('starts_on');
            $table->date('expires_on')->index();
            $table->string('status', 24)->default('pending')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->index(['rider_id', 'status']);
        });

        Schema::create('rider_accident_claims', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('incident_id')->nullable()->constrained('rider_safety_incidents')->nullOnDelete();
            $table->string('claim_type', 40);
            $table->date('incident_date')->index();
            $table->text('description');
            $table->unsignedBigInteger('claimed_amount_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->string('status', 24)->default('submitted')->index();
            $table->string('claim_reference', 120)->nullable()->unique();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->index(['rider_id', 'incident_date']);
        });

        Schema::create('rider_safety_courses', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('validity_days')->nullable();
            $table->boolean('is_required')->default(true)->index();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('rider_training_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('course_id')->constrained('rider_safety_courses')->cascadeOnDelete();
            $table->date('completed_on');
            $table->string('evidence_reference', 500)->nullable();
            $table->string('status', 24)->default('pending')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->index(['rider_id', 'course_id']);
        });

        Schema::create('rider_vehicle_inspections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $table->date('inspected_on')->index();
            $table->unsignedInteger('odometer_reading')->nullable();
            $table->json('checklist');
            $table->text('rider_notes')->nullable();
            $table->string('status', 24)->default('pending')->index();
            $table->date('next_due_on')->nullable()->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->index(['rider_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rider_vehicle_inspections');
        Schema::dropIfExists('rider_training_records');
        Schema::dropIfExists('rider_safety_courses');
        Schema::dropIfExists('rider_accident_claims');
        Schema::dropIfExists('rider_insurance_policies');
    }
};
