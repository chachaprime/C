<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('operating_expenses', function (Blueprint $table): void {
            $table->foreignId('business_id')->nullable()->after('id')->constrained('businesses')->restrictOnDelete();
            $table->index(['business_id', 'status', 'currency_code', 'expense_date'], 'operating_expenses_business_finance_idx');
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            Schema::table('operating_expenses', function (Blueprint $table): void {
                // Keep an index for the FK while dropping the composite finance index.
                $table->index('business_id', 'operating_expenses_business_fk_idx');
                $table->dropIndex('operating_expenses_business_finance_idx');
                $table->dropForeign('operating_expenses_business_id_foreign');
                $table->dropIndex('operating_expenses_business_fk_idx');
                $table->dropColumn('business_id');
            });
        } else {
            Schema::table('operating_expenses', function (Blueprint $table): void {
                $table->dropIndex('operating_expenses_business_finance_idx');
                $table->dropConstrainedForeignId('business_id');
            });
        }
    }
};
