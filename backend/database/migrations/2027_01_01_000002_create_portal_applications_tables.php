<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('portal_role', 60);
            $table->string('status', 40)->default('documents_pending');
            $table->string('legal_name', 180);
            $table->string('business_name', 180)->nullable();
            $table->string('registration_number', 100)->nullable();
            $table->string('phone', 40);
            $table->foreignId('country_id')->constrained()->restrictOnDelete();
            $table->foreignId('city_id')->constrained()->restrictOnDelete();
            $table->string('address', 500);
            $table->json('profile_data')->nullable();
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['portal_role', 'status'], 'portal_apps_role_status_idx');
            $table->index(['user_id', 'status'], 'portal_apps_user_status_idx');
        });

        Schema::create('portal_application_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('portal_application_id')->constrained('portal_applications')->cascadeOnDelete();
            $table->string('document_type', 80);
            $table->string('original_name', 255);
            $table->string('file_path', 500);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('file_size');
            $table->string('status', 40)->default('pending_review');
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['portal_application_id', 'document_type'], 'portal_app_docs_type_idx');
            $table->index(['status', 'document_type'], 'portal_app_docs_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_application_documents');
        Schema::dropIfExists('portal_applications');
    }
};
