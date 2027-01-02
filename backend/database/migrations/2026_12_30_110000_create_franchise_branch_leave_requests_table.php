<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('franchise_branch_leave_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained('franchise_branches')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('franchise_branch_staff')->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('reason', 1000);
            $table->string('status', 20)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status', 'starts_on']);
            $table->index(['staff_id', 'status', 'starts_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_branch_leave_requests');
    }
};
