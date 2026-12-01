<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyImportMode;
use App\Enums\OmopVocabularyLoadMethod;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use Illuminate\Database\Connection;

class VocabularyChunkLoader
{
    private const STAGE_TABLE = 'omop_vocabulary_import_stage';

    private const STREAM_BATCH_ROWS = 2000;

    private const MALFORMED_SAMPLE_LIMIT = 5;

    private const MALFORMED_SAMPLE_BYTES = 300;

    public function __construct(
        private VocabularyChunkReader $reader,
        private VocabularyFileStore $store,
        private VocabularyDatabaseManager $manager,
        private VocabularyChunkLedger $ledger
    ) {
    }

    public function load(OmopVocabularyImportChunk $chunk, OmopVocabularyVersion $version): void
    {
        $columns = VocabularyFileCatalogue::COLUMNS[$chunk->table_name];
        $staged = $this->writeWellFormedLines($chunk, $version, count($columns));

        try {
            $connection = $this->manager->importConnection();
            $connection->transaction(function () use ($connection, $chunk, $version, $columns, $staged) {
                if (! $this->ledger->claim($connection, $chunk)) {
                    return;
                }

                $database = $version->database_name;
                $table = $chunk->table_name;
                $appending = $version->mode === OmopVocabularyImportMode::APPEND;
                $target = $appending ? self::STAGE_TABLE : "{$database}.{$table}";

                if ($appending) {
                    $this->createStage($connection, $database, $table);
                }

                $nullable = $this->manager->nullableColumnsOf($database, $table);
                $rows = $version->load_method === OmopVocabularyLoadMethod::BULK
                    ? $this->bulkLoad($connection, $target, $staged['path'], $columns, $nullable)
                    : $this->streamLoad($connection, $target, $staged['path'], $columns, $nullable);

                if ($appending) {
                    $this->mergeStage($connection, $database, $table, $columns);
                    $connection->statement('DROP TEMPORARY TABLE IF EXISTS '.$this->manager->quote(self::STAGE_TABLE));
                }

                $this->ledger->complete($connection, $chunk, $rows, $staged['malformed_rows'], $staged['malformed_samples']);
            });
        } finally {
            @unlink($staged['path']);
        }
    }

    /**
     * @return array{path: string, malformed_rows: int, malformed_samples: list<string>}
     */
    private function writeWellFormedLines(OmopVocabularyImportChunk $chunk, OmopVocabularyVersion $version, int $columnCount): array
    {
        $file = collect($version->files)->firstWhere('name', $chunk->file);
        $path = tempnam(sys_get_temp_dir(), 'omop_chunk_');
        $out = fopen($path, 'w');
        $malformedRows = 0;
        $samples = [];

        $lines = $this->reader->lines(
            $this->store->forDisk($version->source_disk),
            $version->source_prefix.'/'.$chunk->file,
            (int) $chunk->range_start,
            (int) $chunk->range_end,
            (int) $file['size_bytes']
        );

        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }

            if (substr_count($line, "\t") + 1 !== $columnCount) {
                $malformedRows++;
                if (count($samples) < self::MALFORMED_SAMPLE_LIMIT) {
                    $samples[] = mb_convert_encoding(mb_strcut($line, 0, self::MALFORMED_SAMPLE_BYTES), 'UTF-8', 'UTF-8');
                }

                continue;
            }

            fwrite($out, $line."\n");
        }

        fclose($out);

        return ['path' => $path, 'malformed_rows' => $malformedRows, 'malformed_samples' => $samples];
    }

    private function createStage(Connection $connection, string $database, string $table): void
    {
        $stage = $this->manager->quote(self::STAGE_TABLE);

        $connection->statement("DROP TEMPORARY TABLE IF EXISTS {$stage}");
        $connection->statement(
            "CREATE TEMPORARY TABLE {$stage} SELECT * FROM {$this->manager->qualified($database, $table)} LIMIT 0"
        );
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $nullable
     */
    private function bulkLoad(Connection $connection, string $target, string $path, array $columns, array $nullable): int
    {
        $variables = [];
        $assignments = [];
        foreach ($columns as $index => $column) {
            $variables[] = "@c{$index}";
            $value = in_array($column, $nullable, true) ? "NULLIF(@c{$index}, '')" : "@c{$index}";
            $assignments[] = $this->manager->quote($column)." = {$value}";
        }

        $pdo = $connection->getPdo();
        $sql = 'LOAD DATA LOCAL INFILE '.$pdo->quote($path)
            .' INTO TABLE '.$connection->getQueryGrammar()->wrapTable($target)
            ." CHARACTER SET utf8mb4 FIELDS TERMINATED BY '\\t' ESCAPED BY '' LINES TERMINATED BY '\\n'"
            .' ('.implode(', ', $variables).') SET '.implode(', ', $assignments);

        return (int) $pdo->exec($sql);
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $nullable
     */
    private function streamLoad(Connection $connection, string $target, string $path, array $columns, array $nullable): int
    {
        $handle = fopen($path, 'r');
        $batch = [];
        $rows = 0;

        try {
            while (($line = fgets($handle)) !== false) {
                $values = explode("\t", rtrim($line, "\n"));
                $row = [];
                foreach ($columns as $index => $column) {
                    $row[$column] = $values[$index] === '' && in_array($column, $nullable, true) ? null : $values[$index];
                }
                $batch[] = $row;

                if (count($batch) >= self::STREAM_BATCH_ROWS) {
                    $rows += $connection->table($target)->insertOrIgnore($batch);
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $rows += $connection->table($target)->insertOrIgnore($batch);
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }

    /**
     * @param  list<string>  $columns
     */
    private function mergeStage(Connection $connection, string $database, string $table, array $columns): void
    {
        $target = $this->manager->qualified($database, $table);
        $stage = $this->manager->quote(self::STAGE_TABLE);
        $quoted = array_map(fn (string $column) => $this->manager->quote($column), $columns);
        $columnList = implode(', ', $quoted);
        $primaryKey = $this->manager->primaryKeyOf($database, $table);

        if ($primaryKey === []) {
            $match = implode(' AND ', array_map(fn (string $column) => "existing.{$column} <=> incoming.{$column}", $quoted));
            $incomingColumns = implode(', ', array_map(fn (string $column) => "incoming.{$column}", $quoted));

            $connection->statement(
                "INSERT INTO {$target} ({$columnList}) SELECT DISTINCT {$incomingColumns} FROM {$stage} AS incoming"
                ." WHERE NOT EXISTS (SELECT 1 FROM {$target} AS existing WHERE {$match})"
            );

            return;
        }

        $updates = array_map(
            fn (string $column) => "{$this->manager->quote($column)} = incoming.{$this->manager->quote($column)}",
            array_values(array_diff($columns, $primaryKey))
        );

        $connection->statement(
            "INSERT INTO {$target} ({$columnList}) SELECT * FROM (SELECT {$columnList} FROM {$stage}) AS incoming"
            .' ON DUPLICATE KEY UPDATE '.implode(', ', $updates)
        );
    }
}
