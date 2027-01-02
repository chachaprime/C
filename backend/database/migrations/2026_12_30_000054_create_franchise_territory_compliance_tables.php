<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('franchise_territories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('franchise_business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('country_id')->constrained()->restrictOnDelete();
            $table->foreignId('city_id')->constrained()->restrictOnDelete();
            $table->string('territory_name', 160);
            $table->text('area_description')->nullable();
            $table->json('postal_codes')->nullable();
            $table->string('status', 24)->default('pending_review')->index();
            $table->text('review_note')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['country_id', 'city_id', 'status']);
            $table->unique(['franchise_business_id', 'city_id', 'territory_name'], 'franchise_territory_name_unique');
        });

        Schema::table('franchise_branches', function (Blueprint $table): void {
            $table->foreignId('territory_id')->nullable()->after('city_id')
                ->constrained('franchise_territories')->nullOnDelete();
        });

        Schema::create('franchise_compliance_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('franchise_business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('franchise_branches')->nullOnDelete();
            $table->string('document_type', 60);
            $table->string('document_title', 180);
            $table->string('document_number', 120)->nullable();
            $table->date('issued_on')->nullable();
            $table->date('expires_on')->nullable()->index();
            $table->string('file_path', 500);
            $table->string('original_filename', 255);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('file_size');
            $table->string('status', 24)->default('pending_review')->index();
            $table->text('review_note')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['franchise_business_id', 'status', 'expires_on'], 'fcd_business_status_expiry_idx');
        });

        Schema::create('franchise_agreements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('franchise_business_id')->constrained('businesses')->restrictOnDelete();
            $table->string('version', 40);
            $table->string('title', 180);
            $table->longText('agreement_text');
            $table->string('status', 20)->default('published')->index();
            $table->char('content_sha256', 64);
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->string('acceptance_ip', 45)->nullable();
            $table->string('acceptance_user_agent', 500)->nullable();
            $table->timestamps();
            $table->unique(['franchise_business_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_agreements');
        Schema::dropIfExists('franchise_compliance_documents');
        Schema::table('franchise_branches', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('territory_id');
        });
        Schema::dropIfExists('franchise_territories');
    }
};
