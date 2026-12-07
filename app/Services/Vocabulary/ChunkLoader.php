<?php

namespace App\Services\Vocabulary;

use App\Enums\OmopVocabulary\ChunkStatus;
use App\Enums\OmopVocabulary\LoadMethod;
use App\Exceptions\VocabularyImportException;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use Generator;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

class ChunkLoader
{
    private const CHUNKS_TABLE = 'omop_vocabulary_import_chunks';

    private const STREAM_BATCH_ROWS = 2000;

    private const MALFORMED_SAMPLE_LIMIT = 5;

    private const MALFORMED_SAMPLE_BYTES = 300;

    private const READ_PAST_END_BYTES = 1048576;

    private const WARNING_SAMPLE_LIMIT = 5;

    public function __construct(
        private AthenaFiles $athenaFiles,
        private VersionDatabases $databases,
        private SchemaInspector $schema
    ) {
    }

    public function load(OmopVocabularyImportChunk $chunk, OmopVocabularyVersion $version): void
    {
        $columns = AthenaFiles::COLUMNS[$chunk->table_name];
        $staged = $this->writeWellFormedLines($chunk, $version, count($columns));

        try {
            $connection = $this->databases->importConnection();
            $connection->transaction(function () use ($connection, $chunk, $version, $columns, $staged) {
                if (! $this->claim($connection, $chunk)) {
                    return;
                }

                $database = $version->database_name;
                $table = $chunk->table_name;
                $target = "{$database}.{$table}";
                $nullable = $this->schema->nullableColumnsOf($database, $table);

                $rows = $version->load_method === LoadMethod::BULK
                    ? $this->bulkLoad($connection, $target, $staged['path'], $columns, $nullable)
                    : $this->streamLoad($connection, $target, $staged['path'], $columns, $nullable);

                $this->complete($connection, $chunk, $rows, $staged['malformed_rows'], $staged['malformed_samples']);
            });
        } finally {
            @unlink($staged['path']);
        }
    }

    public function rebuildIndexes(OmopVocabularyImportChunk $chunk, OmopVocabularyVersion $version): void
    {
        $this->schema->addMissingIndexes(
            $version->database_name,
            $chunk->table_name,
            $version->options['deferred_indexes'][$chunk->table_name] ?? []
        );

        $this->complete(DB::connection(), $chunk, 0);
    }

    public function lines(AthenaFiles $athenaFiles, string $path, int $start, int $end, int $fileSize): Generator
    {
        $buffer = '';
        $cursor = 0;
        $bufferStart = max($start - 1, 0);
        $fetchedTo = $bufferStart;
        $ownsNextLine = false;

        while (true) {
            $newline = strpos($buffer, "\n", $cursor);

            if ($newline === false) {
                if ($fetchedTo >= $fileSize) {
                    $lineStart = $bufferStart + $cursor;
                    if ($ownsNextLine && $cursor < strlen($buffer) && $lineStart < $end) {
                        yield rtrim(substr($buffer, $cursor), "\r");
                    }

                    return;
                }

                $buffer = substr($buffer, $cursor);
                $bufferStart += $cursor;
                $cursor = 0;

                $length = min(max($end - $fetchedTo, 0) + self::READ_PAST_END_BYTES, $fileSize - $fetchedTo);
                $buffer .= $athenaFiles->read($path, $fetchedTo, $length);
                $fetchedTo += $length;

                continue;
            }

            $lineStart = $bufferStart + $cursor;
            $line = substr($buffer, $cursor, $newline - $cursor);
            $cursor = $newline + 1;

            if (! $ownsNextLine) {
                $ownsNextLine = true;

                continue;
            }

            if ($lineStart >= $end) {
                return;
            }

            yield rtrim($line, "\r");
        }
    }

    private function claim(Connection $connection, OmopVocabularyImportChunk $chunk): bool
    {
        $status = $connection->table(self::CHUNKS_TABLE)->where('id', $chunk->id)->lockForUpdate()->value('status');

        return $status !== null && $status !== ChunkStatus::DONE->value;
    }

    private function complete(
        Connection $connection,
        OmopVocabularyImportChunk $chunk,
        int $rowsLoaded,
        int $malformedRows = 0,
        array $malformedSamples = []
    ): void {
        $connection->table(self::CHUNKS_TABLE)->where('id', $chunk->id)->update([
            'status' => ChunkStatus::DONE->value,
            'rows_loaded' => $rowsLoaded,
            'malformed_rows' => $malformedRows,
            'malformed_samples' => json_encode($malformedSamples),
            'error' => null,
            'finished_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function writeWellFormedLines(OmopVocabularyImportChunk $chunk, OmopVocabularyVersion $version, int $columnCount): array
    {
        $file = collect($version->files)->firstWhere('name', $chunk->file);
        $path = tempnam($this->databases->chunkDirectory(), 'omop_chunk_');
        $out = fopen($path, 'w');
        $malformedRows = 0;
        $samples = [];

        $lines = $this->lines(
            $this->athenaFiles->forDisk($version->source_disk),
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

    private function bulkLoad(Connection $connection, string $target, string $path, array $columns, array $nullable): int
    {
        $variables = [];
        $assignments = [];
        foreach ($columns as $index => $column) {
            $variables[] = "@c{$index}";
            $value = in_array($column, $nullable, true) ? "NULLIF(@c{$index}, '')" : "@c{$index}";
            $assignments[] = $this->databases->quote($column)." = {$value}";
        }

        $pdo = $connection->getPdo();
        $sql = 'LOAD DATA LOCAL INFILE '.$pdo->quote($path)
            .' INTO TABLE '.$connection->getQueryGrammar()->wrapTable($target)
            ." CHARACTER SET utf8mb4 FIELDS TERMINATED BY '\\t' ESCAPED BY '' LINES TERMINATED BY '\\n'"
            .' ('.implode(', ', $variables).') SET '.implode(', ', $assignments);

        $rows = (int) $pdo->exec($sql);
        $this->failOnWarnings($connection, $target);

        return $rows;
    }

    private function failOnWarnings(Connection $connection, string $target): void
    {
        $count = (int) array_values((array) $connection->selectOne('SHOW COUNT(*) WARNINGS'))[0];
        if ($count === 0) {
            return;
        }

        $samples = array_map(
            fn (object $warning) => $warning->Message,
            $connection->select('SHOW WARNINGS LIMIT '.self::WARNING_SAMPLE_LIMIT)
        );

        throw new VocabularyImportException(
            "Loading {$target} raised {$count} warning(s), so nothing from this chunk was kept: ".implode('; ', $samples),
            'load_warnings'
        );
    }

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
                    $connection->table($target)->insert($batch);
                    $rows += count($batch);
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $connection->table($target)->insert($batch);
                $rows += count($batch);
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }
}
