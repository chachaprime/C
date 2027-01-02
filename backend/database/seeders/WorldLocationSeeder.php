<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class WorldLocationSeeder extends Seeder
{
    public function run(): void
    {
        $countryFile = database_path('data/countries.json');
        if (! is_file($countryFile)) {
            throw new RuntimeException('Country reference data is missing: '.$countryFile);
        }

        $countries = json_decode((string) file_get_contents($countryFile), true, flags: JSON_THROW_ON_ERROR);
        $now = now();

        DB::transaction(function () use ($countries, $now): void {
            $countryRows = array_map(fn (array $country): array => [
                ...$country,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ], $countries);

            DB::table('countries')->upsert(
                $countryRows,
                ['code'],
                ['name', 'currency_code', 'currency_symbol', 'is_active', 'updated_at']
            );

            $countryIds = DB::table('countries')->pluck('id', 'code')->all();
            $seenCitySlugs = [];
            $files = glob(database_path('data/world-cities-*.csv'));
            $files = is_array($files) ? $files : [];
            sort($files, SORT_STRING);

            if ($files === []) {
                throw new RuntimeException('World city reference CSV files are missing.');
            }

            foreach ($files as $file) {
                $handle = fopen($file, 'rb');
                if ($handle === false) {
                    throw new RuntimeException('Unable to read city reference file: '.$file);
                }

                try {
                    fgetcsv($handle);
                    $batch = [];

                    while (($row = fgetcsv($handle)) !== false) {
                        if (count($row) < 4) {
                            continue;
                        }

                        [$geonameId, $countryCode, $name, $region] = $row;
                        $countryId = $countryIds[$countryCode] ?? null;
                        if (! $countryId || trim((string) $name) === '' || ! ctype_digit((string) $geonameId)) {
                            continue;
                        }

                        $name = mb_substr(trim((string) $name), 0, 120);
                        $region = mb_substr(trim((string) $region), 0, 120);
                        $slug = Str::slug($name.'-'.$countryCode.'-'.$geonameId);
                        $slugKey = $countryId.'|'.$slug;
                        if (isset($seenCitySlugs[$slugKey])) {
                            continue;
                        }
                        $seenCitySlugs[$slugKey] = true;
                        $batch[] = [
                            'geoname_id' => (int) $geonameId,
                            'country_id' => $countryId,
                            'name' => $name,
                            'region' => $region !== '' ? $region : null,
                            'slug' => $slug,
                            'is_active' => true,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];

                        if (count($batch) >= 1000) {
                            $this->upsertCities($batch);
                            $batch = [];
                        }
                    }

                    if ($batch !== []) {
                        $this->upsertCities($batch);
                    }
                } finally {
                    fclose($handle);
                }
            }

            $this->command?->info(
                'World locations ready: '.DB::table('countries')->count().' countries/territories and '.
                DB::table('cities')->whereNotNull('geoname_id')->count().' GeoNames cities.'
            );
        });
    }

    private function upsertCities(array $rows): void
    {
        DB::table('cities')->upsert(
            $rows,
            ['country_id', 'slug'],
            ['geoname_id', 'name', 'region', 'is_active', 'updated_at']
        );
    }
}
