<?php

namespace Tests\Traits;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

trait RefreshDatabaseLite
{
    protected static bool $migrated = false;

    protected static $databaseConnection = null;

    protected static $omopConnection = null;

    public function liteSetUp(): void
    {
        parent::setUp();
        $this->refuseToRunAgainstNonTestDatabases();
        if (! static::$migrated) {
            if (env('APP_ENV') === 'testing') {
                Artisan::call('migrate:fresh');
                Artisan::call('db:seed', ['--class' => 'TestingSeeder']);

                Artisan::call('migrate:fresh', [
                    '--database' => 'omop',
                    '--path' => 'database/migrations_omop',
                ]);

                Artisan::call('db:seed', [
                    '--class' => 'MinimalOmopSeeder',
                    '--database' => 'omop',
                ]);

                // LS - Removed for now, as I'm not sure where best placed to put it
                //
                // Artisan::call('db:seed', [
                //     '--class' => 'MinimalDistributionSeeder',
                //     '--database' => 'omop',
                // ]);

                // Artisan::call('db:seed', [
                //     '--class' => 'DistributionConceptViewSeeder',
                //     '--database' => config('database.connections.database') ?? 'omop',
                // ]);

                // Run the fulltext index on omop concept table
                Artisan::call('app:add-full-text-index-to-omop-concepts');

                static::$migrated = true;

                // Store the connection (for SQLite in-memory)
                static::$databaseConnection = DB::connection()->getPdo();
            }
        }

        // Reuse the same connection across tests (fix for SQLite in-memory)
        DB::connection()->setPdo(static::$databaseConnection);

        // Start a manual transaction
        // DB::beginTransaction();
    }

    private function refuseToRunAgainstNonTestDatabases(): void
    {
        $databases = [
            config('database.connections.'.config('database.default').'.database'),
            config('database.connections.omop.database'),
        ];

        foreach ($databases as $database) {
            if (! str_ends_with((string) $database, '_test')) {
                throw new RuntimeException("Refusing to run tests against [{$database}]: test databases must end in _test. Check .env.testing.");
            }
        }

        if (! str_ends_with((string) config('omop.versions.database_prefix'), '_test_')) {
            throw new RuntimeException('Refusing to run tests: OMOP_VERSION_DATABASE_PREFIX must end in _test_ so tests never create or drop real vocabulary version databases.');
        }
    }

    public function tearDown(): void
    {
        // Rollback after each test
        DB::rollBack();

        parent::tearDown();
    }
}
