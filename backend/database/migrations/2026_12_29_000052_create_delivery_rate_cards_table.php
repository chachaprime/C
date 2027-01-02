<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_rate_cards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('country_id')->constrained()->cascadeOnDelete();
            $table->foreignId('city_id')->nullable()->constrained()->cascadeOnDelete();
            $table->char('currency_code', 3);
            $table->decimal('base_fee', 12, 2)->default(0);
            $table->decimal('per_km_fee', 12, 2)->default(0);
            $table->decimal('minimum_fee', 12, 2)->default(0);
            $table->decimal('maximum_fee', 12, 2)->nullable();
            $table->decimal('free_shipping_over', 12, 2)->nullable();
            $table->decimal('included_km', 8, 2)->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->index(['country_id', 'city_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_rate_cards');
    }
};
