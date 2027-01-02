<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('franchise_compliance_reminder_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_id')->constrained('franchise_compliance_documents')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('alert_key', 32);
            $table->timestamp('sent_at');
            $table->timestamps();
            $table->unique(['document_id', 'user_id', 'alert_key'], 'franchise_compliance_reminder_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_compliance_reminder_logs');
    }
};
