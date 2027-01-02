<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('supplier_compliance_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('document_number', 100)->unique();
            $table->string('document_type', 40);
            $table->string('title', 180);
            $table->string('issuing_country', 2)->nullable();
            $table->string('issuing_authority', 180)->nullable();
            $table->date('issued_at')->nullable();
            $table->date('expires_at')->nullable();
            $table->string('file_path', 500);
            $table->string('original_filename', 255);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('file_size');
            $table->string('status', 24)->default('pending_review');
            $table->text('submitter_note')->nullable();
            $table->text('review_note')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'status', 'expires_at'], 'scd_business_status_expiry_idx');
            $table->index(['supplier_id', 'document_type', 'expires_at'], 'scd_supplier_type_expiry_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_compliance_documents');
    }
};
