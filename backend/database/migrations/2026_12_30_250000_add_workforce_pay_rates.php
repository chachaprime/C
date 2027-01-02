<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('factory_workforce_members', function (Blueprint $table): void {
            $table->decimal('hourly_rate', 12, 2)->default(0)->after('primary_skill');
            $table->char('pay_currency_code', 3)->default('CNY')->after('hourly_rate');
        });
    }

    public function down(): void
    {
        Schema::table('factory_workforce_members', function (Blueprint $table): void {
            $table->dropColumn(['hourly_rate', 'pay_currency_code']);
        });
    }
};
