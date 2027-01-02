<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('cities', 'region')) {
            Schema::table('cities', function (Blueprint $table): void {
                $table->string('region', 120)->nullable()->after('name');
            });
        }

        if (! Schema::hasColumn('cities', 'geoname_id')) {
            Schema::table('cities', function (Blueprint $table): void {
                $table->unsignedBigInteger('geoname_id')->nullable()->after('region');
                $table->unique('geoname_id', 'cities_geoname_id_unique');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('cities', 'geoname_id') && ! Schema::hasColumn('cities', 'region')) {
            return;
        }

        $indexes = collect(Schema::getIndexes('cities'))->pluck('name')->all();
        if (in_array('cities_geoname_id_unique', $indexes, true)) {
            Schema::table('cities', function (Blueprint $table): void {
                $table->dropUnique('cities_geoname_id_unique');
            });
        }

        Schema::table('cities', function (Blueprint $table): void {
            $columns = [];
            if (Schema::hasColumn('cities', 'geoname_id')) {
                $columns[] = 'geoname_id';
            }
            if (Schema::hasColumn('cities', 'region')) {
                $columns[] = 'region';
            }
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
