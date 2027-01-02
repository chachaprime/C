<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('b2b_rfqs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('buyer_business_id')->constrained('businesses')->restrictOnDelete();
            $table->string('rfq_number', 48)->unique();
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->char('currency_code', 3);
            $table->date('needed_by')->nullable();
            $table->string('destination_country', 2)->nullable();
            $table->string('destination_city', 120)->nullable();
            $table->string('status', 24)->default('open');
            $table->foreignId('accepted_quote_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['buyer_business_id', 'status', 'created_at']);
        });
        Schema::create('b2b_rfq_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rfq_id')->constrained('b2b_rfqs')->cascadeOnDelete();
            $table->string('product_name', 180);
            $table->string('specification', 1000)->nullable();
            $table->string('sku', 100)->nullable();
            $table->unsignedInteger('quantity');
            $table->string('unit', 30)->default('pcs');
            $table->timestamps();
        });
        Schema::create('b2b_quotes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rfq_id')->constrained('b2b_rfqs')->cascadeOnDelete();
            $table->foreignId('supplier_business_id')->constrained('businesses')->restrictOnDelete();
            $table->string('quote_number', 48)->unique();
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('total_minor');
            $table->date('valid_until')->nullable();
            $table->unsignedInteger('lead_time_days')->nullable();
            $table->string('incoterm', 12)->nullable();
            $table->text('terms')->nullable();
            $table->json('items');
            $table->string('status', 24)->default('submitted');
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['rfq_id', 'supplier_business_id']);
            $table->index(['supplier_business_id', 'status']);
        });
        Schema::create('b2b_rfq_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rfq_id')->constrained('b2b_rfqs')->cascadeOnDelete();
            $table->foreignId('sender_business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('sender_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('message');
            $table->timestamps();
            $table->index(['rfq_id', 'created_at']);
        });
        Schema::table('b2b_rfqs', function (Blueprint $table): void {
            $table->foreign('accepted_quote_id')->references('id')->on('b2b_quotes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('b2b_rfqs', fn (Blueprint $table) => $table->dropForeign(['accepted_quote_id']));
        Schema::dropIfExists('b2b_rfq_messages');
        Schema::dropIfExists('b2b_quotes');
        Schema::dropIfExists('b2b_rfq_items');
        Schema::dropIfExists('b2b_rfqs');
    }
};
