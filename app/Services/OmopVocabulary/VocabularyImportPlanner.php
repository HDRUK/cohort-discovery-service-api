<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyImportChunkStatus;
use App\Enums\OmopVocabularyImportMode;
use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyLoadMethod;
use App\Exceptions\VocabularyImportException;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use Illuminate\Support\Facades\DB;

class VocabularyImportPlanner
{
    private const HEADER_BYTES = 65536;

    private const RELEASE_ROW = 'None';

    public function __construct(
        private VocabularyFileCatalogue $catalogue,
        private VocabularyFileStore $store,
        private VocabularyDatabaseManager $manager,
        private VocabularyBaseCopier $copier
    ) {
    }

    public function plan(OmopVocabularyVersion $version): void
    {
        $store = $this->store->forDisk($version->source_disk);
        $files = $version->recognisedFiles();
        $appending = $version->mode === OmopVocabularyImportMode::APPEND;

        $this->assertImportable($version, $store, $files);

        $release = $this->releaseIn($version, $store, $files);
        $base = $version->baseVersion();
        $baseRelease = $base?->athena_release;

        $database = $this->manager->databaseNameFor($version);
        $this->manager->drop($database);
        $this->manager->create($database);
        $this->manager->migrate($database);
        $deferredIndexes = $this->deferIndexes($database, $appending);

        $chunks = array_merge(
            $base?->database_name !== null ? $this->copier->planChunks($version, $base->database_name) : [],
            $this->loadChunks($version, $files),
            $this->indexChunks($version, $deferredIndexes)
        );

        DB::transaction(function () use ($version, $chunks, $database, $release, $baseRelease, $appending, $deferredIndexes) {
            $version->chunks()->delete();
            foreach (array_chunk($chunks, 500) as $batch) {
                OmopVocabularyImportChunk::insert($batch);
            }

            $version->update([
                'database_name' => $database,
                'athena_release' => $release ?? $baseRelease,
                'load_method' => $this->loadMethod(),
                'options' => array_merge($version->options ?? [], ['deferred_indexes' => $deferredIndexes]),
                'warnings' => $this->warnings($version, $release, $baseRelease),
                'phase' => $appending ? OmopVocabularyImportPhase::COPY : OmopVocabularyImportPhase::LOAD,
                'row_counts' => null,
                'vocabularies' => null,
            ]);
        });
    }

    private function assertImportable(OmopVocabularyVersion $version, VocabularyFileStore $store, array $files): void
    {
        if ($files === []) {
            throw new VocabularyImportException('There are no vocabulary files to import.', 'no_vocabulary_files');
        }

        if ($version->mode === OmopVocabularyImportMode::FRESH) {
            $missing = $this->catalogue->missingRequiredFiles($files);
            if ($missing !== []) {
                throw new VocabularyImportException('A fresh import needs '.implode(', ', $missing).'.', 'missing_files');
            }
        }

        $base = $version->baseVersion();
        if ($version->mode === OmopVocabularyImportMode::APPEND
            && ($base === null || $base->database_name === null || ! $base->status->canBeBase())) {
            throw new VocabularyImportException('The base version for this append no longer exists or has no database.', 'invalid_base');
        }

        foreach ($files as $file) {
            $path = $version->source_prefix.'/'.$file['name'];
            if ($store->size($path) === null) {
                throw new VocabularyImportException("{$file['name']} is missing from storage.", 'missing_files');
            }

            $header = strtok($store->read($path, 0, min(self::HEADER_BYTES, $file['size_bytes'])), "\n");
            $problem = $this->catalogue->headerProblem($file['name'], $file['table'], (string) $header);
            if ($problem !== null) {
                throw new VocabularyImportException($problem, 'invalid_header');
            }
        }
    }

    private function releaseIn(OmopVocabularyVersion $version, VocabularyFileStore $store, array $files): ?string
    {
        $file = collect($files)->firstWhere('table', 'vocabulary');
        if ($file === null) {
            return null;
        }

        $contents = $store->read($version->source_prefix.'/'.$file['name'], 0, $file['size_bytes']);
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
                    'phase' => OmopVocabularyImportPhase::LOAD->value,
                    'table_name' => $file['table'],
                    'file' => $file['name'],
                    'range_start' => $start,
                    'range_end' => min($start + $chunkBytes, $file['size_bytes']),
                    'status' => OmopVocabularyImportChunkStatus::PENDING->value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        return $chunks;
    }

    private function deferIndexes(string $database, bool $appending): array
    {
        $deferred = [];

        foreach ($this->manager->managedTablesIn($database) as $table) {
            $mergeNeedsIndexes = $appending && $this->manager->primaryKeyOf($database, $table) === [];
            $indexes = $mergeNeedsIndexes ? [] : $this->manager->deferrableIndexesOf($database, $table);
            if ($appending) {
                unset($indexes[VocabularyDatabaseManager::PRIMARY_KEY]);
            }
            if ($indexes === []) {
                continue;
            }

            $this->manager->dropIndexes($database, $table, array_keys($indexes));
            $deferred[$table] = $indexes;
        }

        return $deferred;
    }

    private function indexChunks(OmopVocabularyVersion $version, array $deferredIndexes): array
    {
        return array_map(fn (string $table) => [
            'version_id' => $version->id,
            'phase' => OmopVocabularyImportPhase::INDEX->value,
            'table_name' => $table,
            'file' => null,
            'range_start' => null,
            'range_end' => null,
            'status' => OmopVocabularyImportChunkStatus::PENDING->value,
            'created_at' => now(),
            'updated_at' => now(),
        ], array_keys($deferredIndexes));
    }

    private function loadMethod(): OmopVocabularyLoadMethod
    {
        $configured = OmopVocabularyLoadMethod::tryFrom((string) config('omop.imports.load_method'));
        if ($configured !== null) {
            return $configured;
        }

        return $this->manager->localInfileEnabled() ? OmopVocabularyLoadMethod::BULK : OmopVocabularyLoadMethod::STREAM;
    }

    private function warnings(OmopVocabularyVersion $version, ?string $release, ?string $baseRelease): array
    {
        $warnings = array_values(array_filter(
            $version->warnings ?? [],
            fn (array $warning) => $warning['code'] !== 'mixed_release'
        ));

        if ($release !== null && $baseRelease !== null && $release !== $baseRelease) {
            $warnings[] = [
                'code' => 'mixed_release',
                'message' => "These files are from release {$release}, but the base version is {$baseRelease}. "
                    ."Append can't remove ancestor or relationship rows that the newer release dropped, "
                    .'so prefer a fresh import of a full export that includes these vocabularies.',
            ];
        }

        return $warnings;
    }
}
