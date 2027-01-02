<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('factory_export_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dispatch_id')->constrained('factory_dispatches')->restrictOnDelete();
            $table->string('invoice_number', 80);
            $table->date('invoice_date');
            $table->string('seller_name', 180);
            $table->text('seller_address');
            $table->string('buyer_name', 180);
            $table->text('buyer_address');
            $table->string('origin_country', 100);
            $table->string('destination_country', 100);
            $table->string('incoterm', 12);
            $table->string('currency_code', 3);
            $table->decimal('freight_amount', 14, 2)->default(0);
            $table->decimal('insurance_amount', 14, 2)->default(0);
            $table->decimal('other_charges', 14, 2)->default(0);
            $table->decimal('subtotal', 14, 2);
            $table->decimal('grand_total', 14, 2);
            $table->text('declaration_notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'invoice_number']);
            $table->unique('dispatch_id');
            $table->index(['business_id', 'invoice_date']);
        });

        Schema::create('factory_export_document_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('export_document_id')->constrained('factory_export_documents')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product_name', 180);
            $table->string('sku', 100)->nullable();
            $table->string('hs_code', 20);
            $table->string('country_of_origin', 100);
            $table->string('unit_of_measure', 24)->default('pcs');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_value', 14, 2);
            $table->decimal('line_total', 14, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_export_document_items');
        Schema::dropIfExists('factory_export_documents');
    }
};