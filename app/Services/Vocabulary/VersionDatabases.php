<?php

namespace App\Services\Vocabulary;

use App\Exceptions\VocabularyActivationException;
use App\Models\OmopVocabularyVersion;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDO;

class VersionDatabases
{
    public const VERSION_CONNECTION = 'omop_version';

    public const IMPORT_CONNECTION = 'omop_import';

    private const CHUNK_DIRECTORY = 'omop-vocabulary-chunks';

    private const CHARSET = 'utf8mb4';

    private const COLLATION = 'utf8mb4_unicode_ci';

    public const LOCK_KEY = 'omop-vocabulary';

    private const SWAP_LOCK_WAIT_SECONDS = 10;

    private const LOCK_WAIT_TIMEOUT_ERROR = 1205;

    private const MIGRATIONS_PATH = 'database/migrations_omop';

    public function exclusively(callable $callback, ?int $waitSeconds = null): mixed
    {
        return Cache::lock(self::LOCK_KEY, config('omop.versions.lock_seconds'))
            ->block($waitSeconds ?? config('omop.versions.lock_wait_seconds'), $callback);
    }

    public function liveDatabase(): string
    {
        return config('database.connections.omop.database');
    }

    public function databaseNameFor(OmopVocabularyVersion $version): string
    {
        $cdm = preg_replace('/\D/', '', (string) $version->cdm_version);

        return $this->prefix()."cdm{$cdm}_v{$version->id}";
    }

    public function newReferenceDatabaseName(): string
    {
        return $this->prefix().'schema_reference_'.strtolower(Str::random(8));
    }

    public function create(string $database): void
    {
        $this->assertManageable($database);

        DB::statement(
            'CREATE DATABASE IF NOT EXISTS '.$this->quote($database).' CHARACTER SET '.self::CHARSET.' COLLATE '.self::COLLATION
        );
    }

    public function drop(string $database): void
    {
        $this->assertManageable($database);

        DB::statement('DROP DATABASE IF EXISTS '.$this->quote($database));
    }

    public function migrate(string $database): void
    {
        $this->assertManageable($database);
        $this->connectTo($database);

        $exitCode = Artisan::call('migrate', [
            '--database' => self::VERSION_CONNECTION,
            '--path' => self::MIGRATIONS_PATH,
            '--force' => true,
        ]);

        DB::purge(self::VERSION_CONNECTION);

        if ($exitCode !== 0) {
            throw new \RuntimeException("Migrating vocabulary database [{$database}] failed: ".Artisan::output());
        }
    }

    public function connectTo(string $database): string
    {
        config([
            'database.connections.'.self::VERSION_CONNECTION => array_merge(
                config('database.connections.omop'),
                ['url' => null, 'database' => $database, 'charset' => self::CHARSET, 'collation' => self::COLLATION]
            ),
        ]);

        DB::purge(self::VERSION_CONNECTION);

        return self::VERSION_CONNECTION;
    }

    public function versionDatabases(): array
    {
        return collect(DB::select('SELECT SCHEMA_NAME AS name FROM information_schema.SCHEMATA'))
            ->pluck('name')
            ->filter(fn (string $name) => $this->isVersionDatabaseName($name))
            ->values()
            ->all();
    }

    public function managedTablesIn(string $database): array
    {
        $present = collect(DB::select(
            'SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?',
            [$database, 'BASE TABLE']
        ))->pluck('name')->all();

        return array_values(array_intersect(AthenaFiles::tables(), $present));
    }

    public function missingTablesIn(string $database): array
    {
        return array_values(array_diff(AthenaFiles::tables(), $this->managedTablesIn($database)));
    }

    public function importConnection(): Connection
    {
        $name = self::IMPORT_CONNECTION;

        if (config("database.connections.{$name}") === null) {
            $connection = config('database.connections.'.config('database.default'));
            unset($connection['options'][PDO::MYSQL_ATTR_LOCAL_INFILE]);
            $connection['options'][PDO::MYSQL_ATTR_LOCAL_INFILE_DIRECTORY] = $this->chunkDirectory();
            $connection['options'][PDO::ATTR_EMULATE_PREPARES] = true;

            config(["database.connections.{$name}" => $connection]);
        }

        return DB::connection($name);
    }

    public function chunkDirectory(): string
    {
        $directory = sys_get_temp_dir().'/'.self::CHUNK_DIRECTORY;
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }

        return (string) realpath($directory);
    }

    public function localInfileEnabled(): bool
    {
        $setting = $this->importConnection()->selectOne("SHOW VARIABLES LIKE 'local_infile'");

        return strtoupper((string) ($setting->Value ?? '')) === 'ON';
    }

    public function swap(?string $outgoingDatabase, string $incomingDatabase): void
    {
        $live = $this->liveDatabase();
        $liveTables = $this->managedTablesIn($live);

        if ($liveTables !== [] && $outgoingDatabase === null) {
            throw new VocabularyActivationException('The live vocabulary has no version to archive it into.');
        }

        $incomingTables = $this->managedTablesIn($incomingDatabase);
        if ($incomingTables === []) {
            throw new VocabularyActivationException("Vocabulary database [{$incomingDatabase}] holds no vocabulary tables.");
        }

        if ($outgoingDatabase !== null) {
            $this->assertHoldsNoVocabulary($outgoingDatabase);
        }

        $started = microtime(true);
        $this->renameTables(array_merge(
            $this->moves($live, $outgoingDatabase ?? $live, $liveTables),
            $this->moves($incomingDatabase, $live, $incomingTables)
        ));

        Log::info('OMOP vocabulary tables swapped', [
            'live_database' => $live,
            'incoming_database' => $incomingDatabase,
            'outgoing_database' => $outgoingDatabase,
            'tables_in' => $incomingTables,
            'tables_out' => $liveTables,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);
    }

    public function archiveLiveInto(string $database): void
    {
        $live = $this->liveDatabase();
        $liveTables = $this->managedTablesIn($live);

        if ($liveTables === []) {
            return;
        }

        $this->assertHoldsNoVocabulary($database);

        $this->renameTables($this->moves($live, $database, $liveTables));
    }

    public function qualified(string $database, string $table): string
    {
        return $this->quote($database).'.'.$this->quote($table);
    }

    public function quote(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }

    private function renameTables(array $moves): void
    {
        $previousWait = (int) DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS seconds')->seconds;
        DB::statement('SET SESSION lock_wait_timeout = '.self::SWAP_LOCK_WAIT_SECONDS);

        try {
            DB::statement('RENAME TABLE '.implode(', ', $moves));
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) !== self::LOCK_WAIT_TIMEOUT_ERROR) {
                throw $e;
            }

            throw new VocabularyActivationException(
                'Timed out after '.self::SWAP_LOCK_WAIT_SECONDS.'s waiting for queries on the live vocabulary to finish. Nothing was swapped; try again.'
            );
        } finally {
            DB::statement('SET SESSION lock_wait_timeout = '.$previousWait);
        }
    }

    private function prefix(): string
    {
        return config('omop.versions.database_prefix');
    }

    private function assertManageable(string $database): void
    {
        if ($database === $this->liveDatabase()) {
            throw new InvalidArgumentException("Refusing to manage the live vocabulary database [{$database}] directly.");
        }

        if (! $this->isVersionDatabaseName($database)) {
            throw new InvalidArgumentException("[{$database}] is not a vocabulary version database name.");
        }
    }

    private function isVersionDatabaseName(string $database): bool
    {
        return preg_match('/^'.preg_quote($this->prefix(), '/').'(cdm\d+_v\d+|schema_reference_[a-z0-9]+)$/', $database) === 1;
    }

    private function assertHoldsNoVocabulary(string $database): void
    {
        if ($this->managedTablesIn($database) !== []) {
            throw new VocabularyActivationException(
                "Vocabulary database [{$database}] already holds vocabulary tables, so the live tables can't be moved into it."
            );
        }
    }

    private function moves(string $from, string $to, array $tables): array
    {
        return array_map(
            fn (string $table) => $this->qualified($from, $table).' TO '.$this->qualified($to, $table),
            $tables
        );
    }
}
