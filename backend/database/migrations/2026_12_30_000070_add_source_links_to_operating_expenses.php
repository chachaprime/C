<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operating_expenses', function (Blueprint $table): void {
            $table->string('source_type', 40)->nullable()->after('reference');
            $table->unsignedBigInteger('source_id')->nullable()->after('source_type');
            $table->unique(['source_type', 'source_id'], 'operating_expenses_source_unique');
        });
    }

    public function down(): void
    {
        Schema::table('operating_expenses', function (Blueprint $table): void {
            $table->dropUnique('operating_expenses_source_unique');
            $table->dropColumn(['source_type', 'source_id']);
        });
    }
};
