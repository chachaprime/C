<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rider_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $table->string('document_type', 40)->index();
            $table->string('document_number', 120);
            $table->date('issued_on')->nullable();
            $table->date('expires_on')->nullable()->index();
            $table->string('issuing_authority', 160)->nullable();
            $table->string('document_reference', 500)->nullable();
            $table->string('status', 24)->default('pending')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->index(['rider_id', 'document_type', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rider_documents');
    }
};
