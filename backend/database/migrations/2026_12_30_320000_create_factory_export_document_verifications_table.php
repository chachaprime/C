<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('factory_export_document_verifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('export_document_id')->constrained('factory_export_documents')->cascadeOnDelete();
            $table->string('document_type', 48);
            $table->string('reference_number', 140)->nullable();
            $table->string('file_name', 255)->nullable();
            $table->string('status', 24)->default('pending');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['export_document_id', 'document_type'], 'fedv_document_type_uq');
            $table->index(['business_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_export_document_verifications');
    }
};
