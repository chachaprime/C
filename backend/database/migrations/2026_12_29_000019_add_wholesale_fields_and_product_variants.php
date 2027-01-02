<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->unsignedInteger('minimum_order_quantity')->default(1)->after('stock_quantity');
            $table->decimal('wholesale_price', 14, 2)->nullable()->after('compare_at_price');
            $table->unsignedSmallInteger('lead_time_days')->nullable()->after('minimum_order_quantity');
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('sku', 100)->nullable()->unique();
            $table->json('attributes')->nullable();
            $table->decimal('price', 14, 2)->nullable();
            $table->unsignedInteger('stock_quantity')->default(0);
            $table->string('image_path')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['product_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_variants');

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['minimum_order_quantity', 'wholesale_price', 'lead_time_days']);
        });
    }
};
