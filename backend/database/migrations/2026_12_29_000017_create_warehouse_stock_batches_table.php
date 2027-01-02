<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_stock_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('batch_number', 100);
            $table->date('expiry_date')->nullable()->index();
            $table->unsignedInteger('quantity_received');
            $table->unsignedInteger('quantity_remaining');
            $table->dateTime('received_at')->index();
            $table->timestamps();
            $table->unique(['warehouse_id', 'product_id', 'batch_number'], 'wsb_wh_prod_batch_uq');
            $table->index(['warehouse_id', 'product_id', 'expiry_date', 'received_at'], 'warehouse_batch_fifo_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_stock_batches');
    }
};
