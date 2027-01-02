<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('distributor_territories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('country_id')->constrained()->restrictOnDelete();
            $table->foreignId('city_id')->constrained()->restrictOnDelete();
            $table->string('territory_name', 140);
            $table->text('area_description')->nullable();
            $table->json('postal_codes')->nullable();
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'city_id', 'territory_name'], 'distributor_territory_name_unique');
            $table->index(['business_id', 'status', 'city_id']);
        });

        Schema::create('distributor_retailers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('distributor_business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('retailer_business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('territory_id')->constrained('distributor_territories')->restrictOnDelete();
            $table->string('status', 24)->default('pending_review');
            $table->string('contact_name', 120)->nullable();
            $table->string('phone', 40)->nullable();
            $table->text('notes')->nullable();
            $table->text('review_note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['distributor_business_id', 'retailer_business_id'], 'distributor_retailer_unique');
            $table->index(['distributor_business_id', 'status', 'territory_id'], 'dr_business_status_territory_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distributor_retailers');
        Schema::dropIfExists('distributor_territories');
    }
};
