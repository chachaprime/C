<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rider_vehicles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rider_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('vehicle_type', 40);
            $table->string('make', 100)->nullable();
            $table->string('model', 100)->nullable();
            $table->string('registration_number', 80)->unique();
            $table->string('ownership_type', 24)->default('rider_owned');
            $table->unsignedInteger('model_year')->nullable();
            $table->unsignedBigInteger('odometer_km')->default(0);
            $table->string('status', 24)->default('available')->index();
            $table->date('next_service_due_on')->nullable()->index();
            $table->unsignedBigInteger('next_service_odometer_km')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['rider_id', 'status']);
        });

        Schema::create('rider_vehicle_maintenance', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vehicle_id')->constrained('rider_vehicles')->cascadeOnDelete();
            $table->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $table->string('maintenance_type', 40);
            $table->text('description');
            $table->date('service_date')->nullable();
            $table->unsignedBigInteger('odometer_km')->nullable();
            $table->unsignedBigInteger('cost_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->string('status', 24)->default('submitted')->index();
            $table->text('admin_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['vehicle_id', 'status']);
        });

        Schema::create('rider_vehicle_fuel_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vehicle_id')->constrained('rider_vehicles')->cascadeOnDelete();
            $table->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $table->date('filled_on');
            $table->unsignedBigInteger('odometer_km');
            $table->decimal('quantity_litres', 10, 3);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('station', 160)->nullable();
            $table->string('receipt_reference', 500)->nullable();
            $table->string('status', 24)->default('submitted')->index();
            $table->timestamps();
            $table->index(['vehicle_id', 'filled_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rider_vehicle_fuel_logs');
        Schema::dropIfExists('rider_vehicle_maintenance');
        Schema::dropIfExists('rider_vehicles');
    }
};
