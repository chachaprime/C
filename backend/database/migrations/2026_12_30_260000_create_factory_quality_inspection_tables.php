<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('factory_quality_inspections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_order_id')->constrained('production_work_orders')->cascadeOnDelete();
            $table->foreignId('inspector_id')->constrained('users')->restrictOnDelete();
            $table->date('inspected_at');
            $table->string('inspection_stage', 80)->default('final');
            $table->string('result', 24)->default('pending');
            $table->unsignedInteger('sample_quantity')->default(1);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'inspected_at']);
            $table->index(['work_order_id', 'result']);
        });

        Schema::create('factory_quality_defects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inspection_id')->constrained('factory_quality_inspections')->cascadeOnDelete();
            $table->string('defect_code', 64);
            $table->string('severity', 24)->default('minor');
            $table->text('description');
            $table->unsignedInteger('quantity')->default(1);
            $table->string('disposition', 24)->default('open');
            $table->text('resolution_notes')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'disposition']);
            $table->index(['inspection_id', 'severity']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_quality_defects');
        Schema::dropIfExists('factory_quality_inspections');
    }
};
