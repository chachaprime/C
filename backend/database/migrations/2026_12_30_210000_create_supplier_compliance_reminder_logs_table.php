<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('supplier_compliance_reminder_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_id')->constrained('supplier_compliance_documents')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('alert_key', 32);
            $table->timestamp('sent_at');
            $table->timestamps();
            $table->unique(['document_id', 'user_id', 'alert_key'], 'supplier_compliance_reminder_unique');
            $table->index(['user_id', 'sent_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_compliance_reminder_logs');
    }
};
