<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('factory_dispatches', function (Blueprint $table): void {
            $table->uuid('public_tracking_code')->nullable()->unique()->after('tracking_number');
        });

        DB::table('factory_dispatches')->whereNull('public_tracking_code')->orderBy('id')->chunkById(200, function ($dispatches): void {
            foreach ($dispatches as $dispatch) {
                DB::table('factory_dispatches')->where('id', $dispatch->id)->update([
                    'public_tracking_code' => (string) Str::uuid(),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('factory_dispatches', function (Blueprint $table): void {
            $table->dropUnique(['public_tracking_code']);
            $table->dropColumn('public_tracking_code');
        });
    }
};
