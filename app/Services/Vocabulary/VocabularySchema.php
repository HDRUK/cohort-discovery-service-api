<?php

namespace App\Services\Vocabulary;

use Illuminate\Support\Facades\DB;

class VocabularySchema
{
    public const PRIMARY_KEY = 'PRIMARY';

    public function __construct(private VocabularyDatabases $databases)
    {
    }

    public function releaseOf(string $database): ?string
    {
        if (! in_array('vocabulary', $this->databases->managedTablesIn($database), true)) {
            return null;
        }

        return DB::table($database.'.vocabulary')->where('vocabulary_id', 'None')->value('vocabulary_version');
    }

    public function rowCounts(string $database): array
    {
        $counts = [];
        foreach ($this->databases->managedTablesIn($database) as $table) {
            $counts[$table] = DB::table($database.'.'.$table)->count();
        }

        return $counts;
    }

    public function estimatedRowCounts(string $database): array
    {
        return collect($this->databases->managedTablesIn($database))
            ->mapWithKeys(fn (string $table) => [$table => (int) DB::table('information_schema.TABLES')
                ->where('TABLE_SCHEMA', $database)
                ->where('TABLE_NAME', $table)
                ->value('TABLE_ROWS')])
            ->all();
    }

    public function columnsOf(string $database, string $table): array
    {
        return collect(DB::select(
            'SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [$database, $table]
        ))->pluck('name')->all();
    }

    public function nullableColumnsOf(string $database, string $table): array
    {
        return collect(DB::select(
            'SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND IS_NULLABLE = ?',
            [$database, $table, 'YES']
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

    public function dropIndexes(string $database, string $table, array $indexNames): void
    {
        if ($indexNames === []) {
            return;
        }

        $drops = array_map(
            fn (string $name) => $name === self::PRIMARY_KEY ? 'DROP PRIMARY KEY' : 'DROP INDEX '.$this->databases->quote($name),
            $indexNames
        );

        DB::statement('ALTER TABLE '.$this->databases->qualified($database, $table).' '.implode(', ', $drops));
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
                fn (array $column) => $this->databases->quote($column['column']).($column['length'] === null ? '' : "({$column['length']})"),
                $columns
            );
            $adds[] = ($name === self::PRIMARY_KEY ? 'ADD PRIMARY KEY' : 'ADD INDEX '.$this->databases->quote($name))
                .' ('.implode(', ', $parts).')';
        }

        DB::statement('ALTER TABLE '.$this->databases->qualified($database, $table).' '.implode(', ', $adds));
    }

    public function incompleteTablesWarning(string $database): ?array
    {
        $present = $this->databases->managedTablesIn($database);
        $missing = array_values(array_diff(AthenaFiles::REQUIRED_TABLES, $present));
        $empty = array_values(array_filter(
            array_intersect(AthenaFiles::REQUIRED_TABLES, $present),
            fn (string $table) => ! DB::table($database.'.'.$table)->exists()
        ));

        if ($missing === [] && $empty === []) {
            return null;
        }

        return [
            'code' => 'incomplete_tables',
            'message' => 'Required vocabulary tables are '.implode(' and ', array_filter([
                $missing === [] ? null : 'missing ('.implode(', ', $missing).')',
                $empty === [] ? null : 'empty ('.implode(', ', $empty).')',
            ])).'.',
            'missing_tables' => $missing,
            'empty_tables' => $empty,
        ];
    }

    public function differences(string $database): array
    {
        $expected = $this->expectedShape();
        $actual = $this->describe($database);

        $differences = [];
        foreach ($expected as $table => $shape) {
            if (! isset($actual[$table])) {
                $differences[] = "{$table}: table is missing";

                continue;
            }

            array_push(
                $differences,
                ...$this->columnDifferences($table, $shape['columns'], $actual[$table]['columns']),
                ...$this->primaryKeyDifferences($table, $shape['primary'], $actual[$table]['primary'])
            );
        }

        return $differences;
    }

    private function expectedShape(): array
    {
        $reference = $this->databases->newReferenceDatabaseName();
        $this->databases->create($reference);

        try {
            $this->databases->migrate($reference);

            return $this->describe($reference);
        } finally {
            $this->databases->drop($reference);
        }
    }

    private function describe(string $database): array
    {
        $tables = VocabularyDatabases::MANAGED_TABLES;
        $placeholders = implode(',', array_fill(0, count($tables), '?'));
        $bindings = array_merge([$database], $tables);

        $shape = [];
        $columns = DB::select(
            "SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type, IS_NULLABLE AS is_nullable
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ({$placeholders})
             ORDER BY TABLE_NAME, ORDINAL_POSITION",
            $bindings
        );
        foreach ($columns as $column) {
            $nullability = $column->is_nullable === 'YES' ? 'NULL' : 'NOT NULL';
            $shape[$column->table_name]['columns'][$column->column_name] = "{$column->column_type} {$nullability}";
            $shape[$column->table_name]['primary'] ??= [];
        }

        $primaryKeyColumns = DB::select(
            "SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ? AND INDEX_NAME = 'PRIMARY' AND TABLE_NAME IN ({$placeholders})
             ORDER BY TABLE_NAME, SEQ_IN_INDEX",
            $bindings
        );
        foreach ($primaryKeyColumns as $column) {
            $shape[$column->table_name]['primary'][] = $column->column_name;
        }

        return $shape;
    }

    private function columnDifferences(string $table, array $expected, array $actual): array
    {
        $differences = [];

        foreach ($expected as $column => $definition) {
            if (! isset($actual[$column])) {
                $differences[] = "{$table}.{$column}: column is missing";
            } elseif ($actual[$column] !== $definition) {
                $differences[] = "{$table}.{$column}: expected {$definition}, found {$actual[$column]}";
            }
        }

        foreach (array_diff_key($actual, $expected) as $column => $definition) {
            $differences[] = "{$table}.{$column}: unexpected column ({$definition})";
        }

        return $differences;
    }

    private function primaryKeyDifferences(string $table, array $expected, array $actual): array
    {
        if ($expected === $actual) {
            return [];
        }

        $found = $actual === [] ? 'none' : '('.implode(', ', $actual).')';

        return ["{$table}: primary key expected (".implode(', ', $expected)."), found {$found}"];
    }
}
