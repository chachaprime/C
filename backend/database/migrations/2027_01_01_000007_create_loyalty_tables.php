<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('entry_type', 20);
            $table->integer('points');
            $table->string('description', 255);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['order_id', 'entry_type']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('loyalty_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('points_per_currency_unit')->default(1);
            $table->unsignedInteger('points_value_per_currency_unit')->default(100);
            $table->unsignedTinyInteger('maximum_redemption_percent')->default(20);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_settings');
        Schema::dropIfExists('loyalty_transactions');
    }
};
