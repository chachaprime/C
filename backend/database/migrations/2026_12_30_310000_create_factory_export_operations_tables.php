<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('factory_export_clearance_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('export_document_id')->constrained('factory_export_documents')->cascadeOnDelete();
            $table->string('declaration_number', 120)->nullable();
            $table->string('customs_office', 180);
            $table->string('broker_name', 180)->nullable();
            $table->date('submission_date')->nullable();
            $table->string('status', 24)->default('draft');
            $table->boolean('inspection_required')->default(false);
            $table->date('inspection_date')->nullable();
            $table->timestamp('cleared_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique('export_document_id');
            $table->unique(['business_id', 'declaration_number'], 'fecr_business_declaration_uq');
            $table->index(['business_id', 'status']);
        });

        Schema::create('factory_export_clearance_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clearance_record_id')->constrained('factory_export_clearance_records')->cascadeOnDelete();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->string('customs_location', 180)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->index(['business_id', 'occurred_at']);
        });

        Schema::create('factory_shipping_instructions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dispatch_id')->constrained('factory_dispatches')->cascadeOnDelete();
            $table->foreignId('export_document_id')->nullable()->constrained('factory_export_documents')->nullOnDelete();
            $table->string('booking_reference', 120)->nullable();
            $table->string('shipping_line', 180)->nullable();
            $table->string('vessel_name', 180)->nullable();
            $table->string('voyage_number', 100)->nullable();
            $table->string('port_of_loading', 180);
            $table->string('port_of_discharge', 180);
            $table->string('container_number', 40)->nullable();
            $table->string('container_type', 80)->nullable();
            $table->string('seal_number', 80)->nullable();
            $table->unsignedInteger('package_count')->default(1);
            $table->decimal('gross_weight_kg', 14, 3)->nullable();
            $table->decimal('net_weight_kg', 14, 3)->nullable();
            $table->decimal('measurement_cbm', 14, 3)->nullable();
            $table->text('cargo_description');
            $table->string('shipping_marks', 500)->nullable();
            $table->string('shipper_name', 180);
            $table->text('shipper_address');
            $table->string('consignee_name', 180);
            $table->text('consignee_address');
            $table->string('notify_party', 180)->nullable();
            $table->date('cargo_ready_date')->nullable();
            $table->date('etd')->nullable();
            $table->date('eta')->nullable();
            $table->text('special_handling')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique('dispatch_id');
            $table->index(['business_id', 'etd']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_shipping_instructions');
        Schema::dropIfExists('factory_export_clearance_events');
        Schema::dropIfExists('factory_export_clearance_records');
    }
};
