<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('factory_freight_costs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dispatch_id')->constrained('factory_dispatches')->cascadeOnDelete();
            $table->foreignId('export_document_id')->nullable()->constrained('factory_export_documents')->nullOnDelete();
            $table->string('charge_type', 40);
            $table->string('vendor_name', 180)->nullable();
            $table->string('reference_number', 140)->nullable();
            $table->date('invoice_date')->nullable();
            $table->date('due_date')->nullable();
            $table->char('currency_code', 3);
            $table->decimal('amount', 14, 2);
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->string('payment_status', 20)->default('unpaid');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['business_id', 'dispatch_id']);
            $table->index(['business_id', 'payment_status']);
            $table->unique(['business_id', 'reference_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_freight_costs');
    }
};
