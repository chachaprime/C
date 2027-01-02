<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pickup_points', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->string('provider_code', 40)->default('chacha');
            $table->string('external_point_id', 120)->nullable();
            $table->foreignId('country_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('city_id')->nullable()->constrained()->nullOnDelete();
            $table->text('address');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('contact_phone', 32)->nullable();
            $table->json('opening_hours')->nullable();
            $table->foreignId('manager_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->index(['city_id', 'provider_code', 'is_active']);
        });

        Schema::create('pickup_parcels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('pickup_point_id')->constrained()->restrictOnDelete();
            $table->string('tracking_code', 40)->unique();
            $table->string('pickup_code_hash', 255);
            $table->text('pickup_code_encrypted');
            $table->string('pickup_code_last4', 4);
            $table->string('status', 24)->default('in_transit')->index();
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('collected_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('collected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('staff_note')->nullable();
            $table->timestamps();
            $table->index(['pickup_point_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pickup_parcels');
        Schema::dropIfExists('pickup_points');
    }
};
