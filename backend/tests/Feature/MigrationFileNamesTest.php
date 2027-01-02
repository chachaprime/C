<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MigrationFileNamesTest extends TestCase
{
    #[Test]
    public function every_migration_has_a_valid_unique_timestamped_filename(): void
    {
        $files = glob(database_path('migrations/*.php')) ?: [];
        $seen = [];

        self::assertNotEmpty($files, 'No migration files were found.');

        foreach ($files as $file) {
            $filename = basename($file, '.php');

            self::assertMatchesRegularExpression(
                '/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+$/',
                $filename,
                "Invalid migration filename: {$filename}"
            );

            $timestamp = substr($filename, 0, 17);
            $message = sprintf(
                'Duplicate migration timestamp %s: %s and %s',
                $timestamp,
                $seen[$timestamp] ?? '(first occurrence)',
                $filename
            );

            self::assertArrayNotHasKey($timestamp, $seen, $message);
            $seen[$timestamp] = $filename;
        }
    }
}
