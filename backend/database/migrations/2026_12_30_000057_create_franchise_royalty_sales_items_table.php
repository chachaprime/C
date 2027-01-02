<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('franchise_royalty_sales_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('declaration_id')->constrained('franchise_royalty_declarations')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->unsignedBigInteger('line_gross_minor');
            $table->unsignedBigInteger('allocated_refund_minor')->default(0);
            $table->unsignedBigInteger('net_sales_minor');
            $table->timestamps();
            $table->unique(['declaration_id', 'order_item_id'], 'franchise_royalty_sales_item_unique');
            $table->index(['order_id', 'order_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_royalty_sales_items');
    }
};
