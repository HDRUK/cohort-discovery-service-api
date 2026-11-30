<?php

namespace App\Services\OmopVocabulary;

use Illuminate\Support\Facades\DB;

class OmopSchemaInspector
{
    public function __construct(private VocabularyDatabaseManager $manager)
    {
    }

    /**
     * @return list<string>
     */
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

    /**
     * @return array<string, array{columns: array<string, string>, primary: list<string>}>
     */
    private function expectedShape(): array
    {
        $reference = $this->manager->newReferenceDatabaseName();
        $this->manager->create($reference);

        try {
            $this->manager->migrate($reference);

            return $this->describe($reference);
        } finally {
            $this->manager->drop($reference);
        }
    }

    /**
     * @return array<string, array{columns: array<string, string>, primary: list<string>}>
     */
    private function describe(string $database): array
    {
        $tables = VocabularyDatabaseManager::MANAGED_TABLES;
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

    /**
     * @param  array<string, string>  $expected
     * @param  array<string, string>  $actual
     * @return list<string>
     */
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

    /**
     * @param  list<string>  $expected
     * @param  list<string>  $actual
     * @return list<string>
     */
    private function primaryKeyDifferences(string $table, array $expected, array $actual): array
    {
        if ($expected === $actual) {
            return [];
        }

        $found = $actual === [] ? 'none' : '('.implode(', ', $actual).')';

        return ["{$table}: primary key expected (".implode(', ', $expected)."), found {$found}"];
    }
}
