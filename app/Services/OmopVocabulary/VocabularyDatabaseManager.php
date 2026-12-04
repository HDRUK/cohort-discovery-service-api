<?php

namespace App\Services\OmopVocabulary;

use App\Exceptions\VocabularyActivationException;
use App\Models\OmopVocabularyVersion;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDO;

class VocabularyDatabaseManager
{
    public const MANAGED_TABLES = [
        'concept',
        'concept_ancestor',
        'concept_relationship',
        'concept_synonym',
        'vocabulary',
        'domain',
        'concept_class',
        'relationship',
        'drug_strength',
    ];

    public const VERSION_CONNECTION = 'omop_version';

    public const IMPORT_CONNECTION = 'omop_import';

    public const PRIMARY_KEY = 'PRIMARY';

    private const SWAP_LOCK_WAIT_SECONDS = 10;

    private const LOCK_WAIT_TIMEOUT_ERROR = 1205;

    private const MIGRATIONS_PATH = 'database/migrations_omop';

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
            'CREATE DATABASE IF NOT EXISTS '.$this->quote($database).' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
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

    /**
     * @return list<string>
     */
    public function versionDatabases(): array
    {
        return collect(DB::select('SELECT SCHEMA_NAME AS name FROM information_schema.SCHEMATA'))
            ->pluck('name')
            ->filter(fn (string $name) => $this->isVersionDatabaseName($name))
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    public function managedTablesIn(string $database): array
    {
        $present = collect(DB::select(
            'SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?',
            [$database, 'BASE TABLE']
        ))->pluck('name')->all();

        return array_values(array_intersect(self::MANAGED_TABLES, $present));
    }

    /**
     * @return list<string>
     */
    public function missingTablesIn(string $database): array
    {
        return array_values(array_diff(self::MANAGED_TABLES, $this->managedTablesIn($database)));
    }

    public function releaseOf(string $database): ?string
    {
        if (! in_array('vocabulary', $this->managedTablesIn($database), true)) {
            return null;
        }

        return DB::table($database.'.vocabulary')->where('vocabulary_id', 'None')->value('vocabulary_version');
    }

    /**
     * @return array<string, int>
     */
    public function rowCounts(string $database): array
    {
        $counts = [];
        foreach ($this->managedTablesIn($database) as $table) {
            $counts[$table] = DB::table($database.'.'.$table)->count();
        }

        return $counts;
    }

    /**
     * @return list<string>
     */
    public function columnsOf(string $database, string $table): array
    {
        return collect(DB::select(
            'SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [$database, $table]
        ))->pluck('name')->all();
    }

    /**
     * @return list<string>
     */
    public function nullableColumnsOf(string $database, string $table): array
    {
        return collect(DB::select(
            'SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND IS_NULLABLE = ?',
            [$database, $table, 'YES']
        ))->pluck('name')->all();
    }

    /**
     * @return list<string>
     */
    public function primaryKeyOf(string $database, string $table): array
    {
        return collect(DB::select(
            "SELECT COLUMN_NAME AS name FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX",
            [$database, $table]
        ))->pluck('name')->all();
    }

    public function deferrableIndexesOf(string $database, string $table): array
    {
        return collect(DB::select(
            "SELECT INDEX_NAME AS name, COLUMN_NAME AS `column`, SUB_PART AS length FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND (INDEX_NAME = 'PRIMARY' OR NON_UNIQUE = 1)
             ORDER BY INDEX_NAME, SEQ_IN_INDEX",
            [$database, $table]
        ))
            ->groupBy('name')
            ->map(fn ($columns) => $columns->map(fn ($column) => [
                'column' => $column->column,
                'length' => $column->length === null ? null : (int) $column->length,
            ])->values()->all())
            ->all();
    }

    public function stopStatementsOn(string $database): void
    {
        $threadIds = collect(DB::select(
            "SELECT ID FROM information_schema.PROCESSLIST
             WHERE ID <> CONNECTION_ID() AND COMMAND IN ('Query', 'Execute') AND (DB = ? OR INFO LIKE ?)",
            [$database, '%'.$this->quote($database).'%']
        ))->pluck('ID');

        foreach ($threadIds as $threadId) {
            try {
                DB::statement('KILL QUERY '.(int) $threadId);
            } catch (QueryException) {
            }
        }
    }

    public function dropIndexes(string $database, string $table, array $indexNames): void
    {
        if ($indexNames === []) {
            return;
        }

        $drops = array_map(
            fn (string $name) => $name === self::PRIMARY_KEY ? 'DROP PRIMARY KEY' : 'DROP INDEX '.$this->quote($name),
            $indexNames
        );

        DB::statement('ALTER TABLE '.$this->qualified($database, $table).' '.implode(', ', $drops));
    }

    public function addMissingIndexes(string $database, string $table, array $indexes): void
    {
        $missing = array_diff_key($indexes, $this->deferrableIndexesOf($database, $table));
        if ($missing === []) {
            return;
        }

        $adds = [];
        foreach ($missing as $name => $columns) {
            $parts = array_map(
                fn (array $column) => $this->quote($column['column']).($column['length'] === null ? '' : "({$column['length']})"),
                $columns
            );
            $adds[] = ($name === self::PRIMARY_KEY ? 'ADD PRIMARY KEY' : 'ADD INDEX '.$this->quote($name))
                .' ('.implode(', ', $parts).')';
        }

        DB::statement('ALTER TABLE '.$this->qualified($database, $table).' '.implode(', ', $adds));
    }

    public function hasRows(string $database, string $table): bool
    {
        return DB::table($database.'.'.$table)->exists();
    }

    /**
     * @param  list<string>  $requiredTables
     * @return array{missing: list<string>, empty: list<string>}
     */
    public function incompleteTablesIn(string $database, array $requiredTables): array
    {
        $present = $this->managedTablesIn($database);
        $missing = array_values(array_diff($requiredTables, $present));
        $empty = array_values(array_filter(
            array_intersect($requiredTables, $present),
            fn (string $table) => ! $this->hasRows($database, $table)
        ));

        return ['missing' => $missing, 'empty' => $empty];
    }

    public function estimatedRowsOf(string $database, string $table): int
    {
        return (int) DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', $database)
            ->where('TABLE_NAME', $table)
            ->value('TABLE_ROWS');
    }

    public function importConnection(): Connection
    {
        $name = self::IMPORT_CONNECTION;

        if (config("database.connections.{$name}") === null) {
            $connection = config('database.connections.'.config('database.default'));
            $connection['options'][PDO::MYSQL_ATTR_LOCAL_INFILE] = true;

            config(["database.connections.{$name}" => $connection]);
        }

        return DB::connection($name);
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

        $this->renameTables(array_merge(
            $this->moves($live, $outgoingDatabase ?? $live, $liveTables),
            $this->moves($incomingDatabase, $live, $incomingTables)
        ));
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

    public function connectTo(string $database): string
    {
        config([
            'database.connections.'.self::VERSION_CONNECTION => array_merge(
                config('database.connections.omop'),
                ['database' => $database]
            ),
        ]);

        DB::purge(self::VERSION_CONNECTION);

        return self::VERSION_CONNECTION;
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
        $pattern = '/^'.preg_quote($this->prefix(), '/').'(cdm\d+_v\d+|schema_reference_[a-z0-9]+)$/';

        return preg_match($pattern, $database) === 1;
    }

    private function assertHoldsNoVocabulary(string $database): void
    {
        if ($this->managedTablesIn($database) !== []) {
            throw new VocabularyActivationException(
                "Vocabulary database [{$database}] already holds vocabulary tables, so the live tables can't be moved into it."
            );
        }
    }

    /**
     * @param  list<string>  $tables
     * @return list<string>
     */
    private function moves(string $from, string $to, array $tables): array
    {
        return array_map(
            fn (string $table) => $this->qualified($from, $table).' TO '.$this->qualified($to, $table),
            $tables
        );
    }

    public function qualified(string $database, string $table): string
    {
        return $this->quote($database).'.'.$this->quote($table);
    }

    public function quote(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }
}
