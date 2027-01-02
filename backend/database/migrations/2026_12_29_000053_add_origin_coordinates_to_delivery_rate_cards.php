<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_rate_cards', function (Blueprint $table): void {
            $table->decimal('origin_latitude', 10, 7)->nullable();
            $table->decimal('origin_longitude', 10, 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('delivery_rate_cards', function (Blueprint $table): void {
            $table->dropColumn(['origin_latitude', 'origin_longitude']);
        });
    }
};
