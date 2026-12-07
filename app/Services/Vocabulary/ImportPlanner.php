<?php

namespace App\Services\Vocabulary;

use App\Enums\OmopVocabulary\ChunkStatus;
use App\Enums\OmopVocabulary\ImportPhase;
use App\Enums\OmopVocabulary\LoadMethod;
use App\Enums\OmopVocabulary\VersionSource;
use App\Exceptions\VocabularyImportException;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ImportPlanner
{
    private const BYTES_PER_MB = 1048576;

    private const HEADER_BYTES = 65536;

    private const RELEASE_ROW = 'None';

    public function __construct(
        private AthenaFiles $athenaFiles,
        private VersionDatabases $databases,
        private SchemaInspector $schema
    ) {
    }

    public function create(
        string $label,
        ?int $chunkSizeMb,
        array $files,
        VersionSource $source,
        string $sourceDisk,
        string $sourcePrefix,
        ?int $createdBy
    ): OmopVocabularyVersion {
        $described = $this->athenaFiles->describe($files);
        $this->assertFilesImportable($described);

        return OmopVocabularyVersion::createInStatus(OmopVocabularyVersion::STATUS_UPLOADING, [
            'label' => $label,
            'source' => $source,
            'cdm_version' => config('omop.cdm_version'),
            'source_disk' => $sourceDisk,
            'source_prefix' => $sourcePrefix,
            'files' => $described,
            'options' => [
                'chunk_size_bytes' => ($chunkSizeMb ?? config('omop.imports.chunk_size_mb')) * self::BYTES_PER_MB,
            ],
            'warnings' => $this->athenaFiles->skippedFileWarnings($described),
            'created_by' => $createdBy,
        ]);
    }

    public function plan(OmopVocabularyVersion $version): void
    {
        $athenaFiles = $this->athenaFiles->forDisk($version->source_disk);
        $files = $version->recognisedFiles();

        $this->assertStoredFilesImportable($version, $athenaFiles, $files);

        $release = $this->releaseIn($version, $athenaFiles, $files);

        $database = $this->databases->databaseNameFor($version);
        $this->databases->drop($database);
        $this->databases->create($database);
        $this->databases->migrate($database);
        $deferredIndexes = $this->deferIndexes($database);

        $chunks = array_merge(
            $this->loadChunks($version, $files),
            $this->indexChunks($version, $deferredIndexes)
        );

        DB::transaction(function () use ($version, $chunks, $database, $release, $deferredIndexes) {
            $version->chunks()->delete();
            foreach (array_chunk($chunks, 500) as $batch) {
                OmopVocabularyImportChunk::insert($batch);
            }

            $version->update([
                'database_name' => $database,
                'athena_release' => $release,
                'load_method' => $this->loadMethod(),
                'options' => array_merge($version->options ?? [], ['deferred_indexes' => $deferredIndexes]),
                'phase' => ImportPhase::LOAD,
                'row_counts' => null,
                'vocabularies' => null,
            ]);
        });

        Log::info('OMOP vocabulary import planned', [
            'version_id' => $version->id,
            'database' => $database,
            'release' => $release,
            'chunks' => count($chunks),
            'load_method' => $version->load_method?->value,
        ]);
    }

    private function assertFilesImportable(array $described): void
    {
        if (array_filter(array_column($described, 'table')) === []) {
            throw new VocabularyImportException('None of the files is a vocabulary table.', 'no_vocabulary_files');
        }

        $duplicates = $this->athenaFiles->duplicateTables($described);
        if ($duplicates !== []) {
            throw new VocabularyImportException(
                'More than one file was given for: '.implode(', ', $duplicates).'.',
                'duplicate_files'
            );
        }

        $missing = $this->athenaFiles->missingRequiredFiles($described);
        if ($missing !== []) {
            throw new VocabularyImportException('An import needs '.implode(', ', $missing).'.', 'missing_files');
        }
    }

    private function assertStoredFilesImportable(OmopVocabularyVersion $version, AthenaFiles $athenaFiles, array $files): void
    {
        $this->assertFilesImportable($files);

        foreach ($files as $file) {
            $path = $version->source_prefix.'/'.$file['name'];
            $storedSize = $athenaFiles->size($path);
            if ($storedSize === null) {
                throw new VocabularyImportException("{$file['name']} is missing from storage.", 'missing_files');
            }

            if ($storedSize !== $file['size_bytes']) {
                throw new VocabularyImportException(
                    "{$file['name']} in storage is {$storedSize} bytes but the source was {$file['size_bytes']} bytes. "
                    .'The copy was probably cut short; import the files again.',
                    'incomplete_files'
                );
            }

            $header = strtok($athenaFiles->read($path, 0, min(self::HEADER_BYTES, $file['size_bytes'])), "\n");
            $problem = $this->athenaFiles->headerProblem($file['name'], $file['table'], (string) $header);
            if ($problem !== null) {
                throw new VocabularyImportException($problem, 'invalid_header');
            }
        }
    }

    private function releaseIn(OmopVocabularyVersion $version, AthenaFiles $athenaFiles, array $files): ?string
    {
        $file = collect($files)->firstWhere('table', 'vocabulary');
        if ($file === null) {
            return null;
        }

        $contents = $athenaFiles->read($version->source_prefix.'/'.$file['name'], 0, $file['size_bytes']);
        foreach (explode("\n", $contents) as $line) {
            $fields = explode("\t", rtrim($line, "\r"));
            if ($fields[0] === self::RELEASE_ROW && isset($fields[3])) {
                return $fields[3];
            }
        }

        return null;
    }

    private function loadChunks(OmopVocabularyVersion $version, array $files): array
    {
        $chunkBytes = max(1, $version->chunkSizeBytes());
        $chunks = [];

        foreach ($files as $file) {
            for ($start = 0; $start < $file['size_bytes']; $start += $chunkBytes) {
                $chunks[] = [
                    'version_id' => $version->id,
                    'phase' => ImportPhase::LOAD->value,
                    'table_name' => $file['table'],
                    'file' => $file['name'],
                    'range_start' => $start,
                    'range_end' => min($start + $chunkBytes, $file['size_bytes']),
                    'status' => ChunkStatus::PENDING->value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        return $chunks;
    }

    private function deferIndexes(string $database): array
    {
        $deferred = [];

        foreach ($this->databases->managedTablesIn($database) as $table) {
            $indexes = $this->schema->deferrableIndexesOf($database, $table);
            if ($indexes === []) {
                continue;
            }

            $this->schema->dropIndexes($database, $table, array_keys($indexes));
            $deferred[$table] = $indexes;
        }

        return $deferred;
    }

    private function indexChunks(OmopVocabularyVersion $version, array $deferredIndexes): array
    {
        return array_map(fn (string $table) => [
            'version_id' => $version->id,
            'phase' => ImportPhase::INDEX->value,
            'table_name' => $table,
            'file' => null,
            'range_start' => null,
            'range_end' => null,
            'status' => ChunkStatus::PENDING->value,
            'created_at' => now(),
            'updated_at' => now(),
        ], array_keys($deferredIndexes));
    }

    private function loadMethod(): LoadMethod
    {
        $configured = LoadMethod::tryFrom((string) config('omop.imports.load_method'));
        if ($configured !== null) {
            return $configured;
        }

        return $this->databases->localInfileEnabled() ? LoadMethod::BULK : LoadMethod::STREAM;
    }
}
