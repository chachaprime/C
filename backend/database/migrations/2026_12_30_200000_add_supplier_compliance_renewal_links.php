<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('supplier_compliance_documents', function (Blueprint $table): void {
            $table->foreignId('supersedes_document_id')->nullable()->after('supplier_id')
                ->constrained('supplier_compliance_documents')->restrictOnDelete();
            $table->index(['supplier_id', 'document_type', 'supersedes_document_id'], 'supplier_compliance_renewal_index');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_compliance_documents', function (Blueprint $table): void {
            $table->dropIndex('supplier_compliance_renewal_index');
            $table->dropConstrainedForeignId('supersedes_document_id');
        });
    }
};