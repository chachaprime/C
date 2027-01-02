<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rider_shifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 120);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('timezone', 64)->default('UTC');
            $table->unsignedSmallInteger('grace_minutes')->default(10);
            $table->string('status', 16)->default('scheduled')->index();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['rider_id', 'starts_at', 'status']);
        });

        Schema::create('rider_attendances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('shift_id')->unique()->constrained('rider_shifts')->cascadeOnDelete();
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('checked_out_at')->nullable();
            $table->unsignedInteger('worked_minutes')->nullable();
            $table->string('status', 16)->default('pending')->index();
            $table->unsignedInteger('late_minutes')->default(0);
            $table->text('rider_note')->nullable();
            $table->timestamps();
            $table->index(['rider_id', 'status', 'checked_in_at']);
        });

        Schema::create('rider_leave_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('reason', 1000);
            $table->string('status', 16)->default('pending')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->index(['rider_id', 'starts_on', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rider_leave_requests');
        Schema::dropIfExists('rider_attendances');
        Schema::dropIfExists('rider_shifts');
    }
};
