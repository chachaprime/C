<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('factory_certificates_of_origin', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('export_document_id')->constrained('factory_export_documents')->cascadeOnDelete();
            $table->string('certificate_reference', 100)->nullable();
            $table->date('declaration_date');
            $table->string('exporter_name', 180);
            $table->text('exporter_address');
            $table->string('consignee_name', 180);
            $table->text('consignee_address');
            $table->string('origin_country', 100);
            $table->string('destination_country', 100);
            $table->string('origin_criterion', 80);
            $table->string('issuing_authority', 180)->nullable();
            $table->string('status', 20)->default('prepared');
            $table->text('remarks')->nullable();
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique('export_document_id');
            $table->unique(['business_id', 'certificate_reference'], 'fco_business_certificate_uq');
            $table->index(['business_id', 'status', 'declaration_date'], 'fco_business_status_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_certificates_of_origin');
    }
};
