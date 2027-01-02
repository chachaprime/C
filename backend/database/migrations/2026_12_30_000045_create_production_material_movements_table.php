<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('production_material_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('production_material_id')->constrained('production_materials')->restrictOnDelete();
            $table->foreignId('work_order_id')->nullable()->constrained('production_work_orders')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('movement_type', 16);
            $table->unsignedInteger('quantity_change');
            $table->unsignedInteger('quantity_before');
            $table->unsignedInteger('quantity_after');
            $table->string('reference', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'production_material_id', 'created_at'], 'production_material_movements_lookup');
            $table->index(['work_order_id', 'movement_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_material_movements');
    }
};
