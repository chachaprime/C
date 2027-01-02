<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_variant_stocks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->unsignedInteger('quantity')->default(0);
            $table->timestamps();
            $table->unique(['warehouse_id', 'product_variant_id']);
            $table->index(['product_id', 'quantity']);
        });

        Schema::table('warehouse_movements', function (Blueprint $table): void {
            $table->foreignId('product_variant_id')
                ->nullable()
                ->after('product_id')
                ->constrained('product_variants')
                ->nullOnDelete();
            $table->index(['warehouse_id', 'product_variant_id', 'created_at'], 'warehouse_variant_movement_lookup');
        });

        Schema::table('warehouse_transfers', function (Blueprint $table): void {
            $table->foreignId('product_variant_id')
                ->nullable()
                ->after('product_id')
                ->constrained('product_variants')
                ->nullOnDelete();
            $table->index(['business_id', 'product_variant_id', 'status'], 'warehouse_variant_transfer_lookup');
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_transfers', function (Blueprint $table): void {
            $table->dropIndex('warehouse_variant_transfer_lookup');
            $table->dropConstrainedForeignId('product_variant_id');
        });

        Schema::table('warehouse_movements', function (Blueprint $table): void {
            $table->dropIndex('warehouse_variant_movement_lookup');
            $table->dropConstrainedForeignId('product_variant_id');
        });

        Schema::dropIfExists('warehouse_variant_stocks');
    }
};
