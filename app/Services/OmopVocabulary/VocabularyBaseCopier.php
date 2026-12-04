<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyImportChunkStatus;
use App\Enums\OmopVocabularyImportPhase;
use App\Exceptions\VocabularyImportException;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use Illuminate\Support\Facades\DB;

class VocabularyBaseCopier
{
    public const RANGE_COLUMNS = [
        'concept' => 'concept_id',
        'concept_ancestor' => 'ancestor_concept_id',
        'concept_relationship' => 'concept_id_1',
        'concept_synonym' => 'concept_id',
        'drug_strength' => 'drug_concept_id',
    ];

    public function __construct(
        private VocabularyDatabaseManager $manager,
        private VocabularyChunkLedger $ledger
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function planChunks(OmopVocabularyVersion $version, string $sourceDatabase): array
    {
        $chunks = [];
        $rowsPerChunk = max(1, (int) config('omop.imports.copy_chunk_rows'));

        foreach ($this->manager->managedTablesIn($sourceDatabase) as $table) {
            $column = self::RANGE_COLUMNS[$table] ?? null;
            if ($column === null) {
                $chunks[] = $this->chunk($version, $table, null, null);

                continue;
            }

            $bounds = DB::table("{$sourceDatabase}.{$table}")->selectRaw("MIN({$column}) AS low, MAX({$column}) AS high")->first();
            if ($bounds->low === null) {
                continue;
            }

            $low = (int) $bounds->low;
            $high = (int) $bounds->high;
            $buckets = max(1, (int) ceil($this->manager->estimatedRowsOf($sourceDatabase, $table) / $rowsPerChunk));
            $step = intdiv($high - $low, $buckets) + 1;

            for ($start = $low; $start <= $high; $start += $step) {
                $chunks[] = $this->chunk($version, $table, $start, min($start + $step, $high + 1));
            }
        }

        return $chunks;
    }

    public function copy(OmopVocabularyImportChunk $chunk, OmopVocabularyVersion $version): void
    {
        $source = $version->baseVersion()?->database_name;
        if ($source === null) {
            throw new VocabularyImportException('The base version for this append no longer has a database.', 'invalid_base');
        }

        $target = $version->database_name;
        $table = $chunk->table_name;
        $columnList = implode(', ', array_map(
            fn (string $column) => $this->manager->quote($column),
            $this->manager->columnsOf($target, $table)
        ));

        $sql = "INSERT INTO {$this->manager->qualified($target, $table)} ({$columnList})"
            ." SELECT {$columnList} FROM {$this->manager->qualified($source, $table)}";
        $bindings = [];

        if ($chunk->range_start !== null) {
            $column = $this->manager->quote(self::RANGE_COLUMNS[$table]);
            $sql .= " WHERE {$column} >= ? AND {$column} < ?";
            $bindings = [$chunk->range_start, $chunk->range_end];
        }

        $connection = $this->manager->importConnection();
        $connection->transaction(function () use ($connection, $chunk, $sql, $bindings) {
            if (! $this->ledger->claim($connection, $chunk)) {
                return;
            }

            $rows = $connection->affectingStatement($sql, $bindings);
            $this->ledger->complete($connection, $chunk, $rows);
        });
    }

    private function chunk(OmopVocabularyVersion $version, string $table, ?int $start, ?int $end): array
    {
        return [
            'version_id' => $version->id,
            'phase' => OmopVocabularyImportPhase::COPY->value,
            'table_name' => $table,
            'file' => null,
            'range_start' => $start,
            'range_end' => $end,
            'status' => OmopVocabularyImportChunkStatus::PENDING->value,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
