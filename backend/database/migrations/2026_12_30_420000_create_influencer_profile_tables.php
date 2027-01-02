<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('influencer_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('display_name', 120);
            $table->text('bio')->nullable();
            $table->string('content_niche', 100)->nullable();
            $table->string('primary_language', 40)->nullable();
            $table->foreignId('country_id')->nullable()->constrained()->nullOnDelete();
            $table->string('website_url', 2048)->nullable();
            $table->string('status', 24)->default('draft')->index();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('influencer_social_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('platform_code', 32);
            $table->string('handle', 120);
            $table->string('profile_url', 2048);
            $table->unsignedBigInteger('follower_count')->default(0);
            $table->decimal('engagement_rate', 5, 2)->nullable();
            $table->string('verification_status', 24)->default('unverified')->index();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'platform_code', 'handle'], 'influencer_social_account_unique');
            $table->index(['user_id', 'platform_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('influencer_social_accounts');
        Schema::dropIfExists('influencer_profiles');
    }
};
