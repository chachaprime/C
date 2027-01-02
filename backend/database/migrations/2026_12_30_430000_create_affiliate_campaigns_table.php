<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('affiliate_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('tracking_link_id')->nullable()->constrained('affiliate_links')->nullOnDelete();
            $table->string('campaign_name', 140);
            $table->string('channel_code', 32)->default('social');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedBigInteger('budget_minor')->default(0);
            $table->char('currency_code', 3)->default('USD');
            $table->string('target_audience', 180)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 24)->default('draft')->index();
            $table->timestamps();
            $table->index(['affiliate_user_id', 'status', 'start_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_campaigns');
    }
};
