<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('distributor_retailer_credit_facility_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('retailer_link_id')->constrained(table: 'distributor_retailers', indexName: 'drcfa_retailer_fk')->restrictOnDelete();
            $table->unsignedBigInteger('previous_limit_minor');
            $table->unsignedBigInteger('new_limit_minor');
            $table->char('previous_currency', 3);
            $table->char('new_currency', 3);
            $table->string('previous_terms', 40);
            $table->string('new_terms', 40);
            $table->text('change_note');
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['retailer_link_id', 'created_at'], 'drcfa_retailer_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distributor_retailer_credit_facility_audits');
    }
};
