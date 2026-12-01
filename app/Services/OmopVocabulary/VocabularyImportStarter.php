<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyImportMode;
use App\Enums\OmopVocabularyVersionSource;
use App\Enums\OmopVocabularyVersionStatus;
use App\Exceptions\VocabularyImportException;
use App\Models\OmopVocabularyVersion;

class VocabularyImportStarter
{
    private const BYTES_PER_MB = 1048576;

    public function __construct(
        private VocabularyFileCatalogue $catalogue,
        private BaselineVocabularyRegistrar $registrar,
        private VocabularyLock $lock
    ) {
    }

    /**
     * @param  list<array{name: string, size_bytes: int}>  $files
     */
    public function create(
        string $label,
        OmopVocabularyImportMode $mode,
        ?int $baseVersionId,
        ?int $chunkSizeMb,
        array $files,
        OmopVocabularyVersionSource $source,
        string $sourceDisk,
        string $sourcePrefix,
        ?int $createdBy,
        ?int $rerunOfVersionId = null
    ): OmopVocabularyVersion {
        $described = $this->catalogue->describe($files);
        $this->assertFilesImportable($described, $mode);

        $base = $mode === OmopVocabularyImportMode::APPEND ? $this->resolveBase($baseVersionId) : null;

        return OmopVocabularyVersion::create([
            'label' => $label,
            'source' => $source,
            'mode' => $mode,
            'base_version_id' => $base?->id,
            'rerun_of_version_id' => $rerunOfVersionId,
            'status' => OmopVocabularyVersionStatus::UPLOADING,
            'cdm_version' => config('omop.cdm_version'),
            'source_disk' => $sourceDisk,
            'source_prefix' => $sourcePrefix,
            'files' => $described,
            'options' => [
                'chunk_size_bytes' => ($chunkSizeMb ?? config('omop.imports.chunk_size_mb')) * self::BYTES_PER_MB,
                'load_concurrency' => (int) config('omop.imports.load_concurrency'),
            ],
            'warnings' => array_merge(
                $this->catalogue->skippedFileWarnings($described),
                $this->baseWarnings($base)
            ),
            'created_by' => $createdBy,
        ]);
    }

    public function rerun(
        OmopVocabularyVersion $original,
        OmopVocabularyImportMode $mode,
        ?int $baseVersionId,
        ?int $chunkSizeMb,
        ?int $createdBy
    ): OmopVocabularyVersion {
        if ($original->source_prefix === null || $original->files === null) {
            throw new VocabularyImportException("Version {$original->id} has no uploaded files to re-run.", 'no_files');
        }

        $chunkSizeMb ??= (int) round($original->chunkSizeBytes() / self::BYTES_PER_MB);

        return $this->create(
            $original->label,
            $mode,
            $baseVersionId,
            max(1, $chunkSizeMb),
            array_map(fn (array $file) => ['name' => $file['name'], 'size_bytes' => $file['size_bytes']], $original->files),
            $original->source,
            $original->source_disk,
            $original->source_prefix,
            $createdBy,
            $original->id
        );
    }

    private function assertFilesImportable(array $described, OmopVocabularyImportMode $mode): void
    {
        if (array_filter(array_column($described, 'table')) === []) {
            throw new VocabularyImportException('None of the files is a vocabulary table.', 'no_vocabulary_files');
        }

        $duplicates = $this->catalogue->duplicateTables($described);
        if ($duplicates !== []) {
            throw new VocabularyImportException(
                'More than one file was given for: '.implode(', ', $duplicates).'.',
                'duplicate_files'
            );
        }

        if ($mode === OmopVocabularyImportMode::FRESH) {
            $missing = $this->catalogue->missingRequiredFiles($described);
            if ($missing !== []) {
                throw new VocabularyImportException('A fresh import needs '.implode(', ', $missing).'.', 'missing_files');
            }
        }
    }

    private function resolveBase(?int $baseVersionId): OmopVocabularyVersion
    {
        if ($baseVersionId === null) {
            $this->lock->run(fn () => $this->registrar->ensure());

            $base = OmopVocabularyVersion::whereIn('status', [OmopVocabularyVersionStatus::READY, OmopVocabularyVersionStatus::ACTIVE])
                ->orderByDesc('id')
                ->first();
        } else {
            $base = OmopVocabularyVersion::find($baseVersionId);
        }

        if ($base === null && $baseVersionId === null) {
            throw new VocabularyImportException(
                'There is no vocabulary to append onto yet. Run a fresh import of a full Athena release first.',
                'no_base_available'
            );
        }

        if ($base === null || ! $base->status->canBeBase() || $base->database_name === null) {
            throw new VocabularyImportException('Append needs a base version that is ready, active or archived.', 'invalid_base');
        }

        if ($base->cdm_version !== config('omop.cdm_version')) {
            throw new VocabularyImportException(
                "The base version uses OMOP CDM {$base->cdm_version}, not ".config('omop.cdm_version').'.',
                'invalid_base'
            );
        }

        return $base;
    }

    private function baseWarnings(?OmopVocabularyVersion $base): array
    {
        if ($base === null || $base->status === OmopVocabularyVersionStatus::ACTIVE) {
            return [];
        }

        return [[
            'code' => 'base_not_active',
            'message' => "This appends onto version {$base->id} ({$base->label}), which isn't the active version, so it includes that version's changes too.",
        ]];
    }
}
