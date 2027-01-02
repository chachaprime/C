<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commission_rules', function (Blueprint $table): void {
            $table->date('effective_to')->nullable()->after('effective_from');
        });

        $rules = DB::table('commission_rules')
            ->orderBy('business_id')
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get(['id', 'business_id', 'effective_from', 'is_active', 'updated_at']);

        foreach ($rules->groupBy('business_id') as $sellerRules) {
            $sellerRules = $sellerRules->values();
            for ($index = 0; $index < $sellerRules->count() - 1; $index++) {
                $nextStart = new DateTimeImmutable($sellerRules[$index + 1]->effective_from);
                $endDate = $nextStart->modify('-1 day')->format('Y-m-d');
                DB::table('commission_rules')
                    ->where('id', $sellerRules[$index]->id)
                    ->update(['effective_to' => $endDate]);
            }

            $lastRule = $sellerRules->last();
            if (! $lastRule->is_active) {
                DB::table('commission_rules')
                    ->where('id', $lastRule->id)
                    ->update(['effective_to' => substr((string) $lastRule->updated_at, 0, 10)]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('commission_rules', function (Blueprint $table): void {
            $table->dropColumn('effective_to');
        });
    }
};
