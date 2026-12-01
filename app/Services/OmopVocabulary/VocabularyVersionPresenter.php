<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyImportChunkStatus;
use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyVersionStatus;
use App\Models\DistributionUnknownConcept;
use App\Models\OmopVocabularyConceptChange;
use App\Models\OmopVocabularyConceptImpact;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class VocabularyVersionPresenter
{
    private const BYTES_PER_MB = 1048576;

    private const FINISHED_STATUSES = [
        OmopVocabularyVersionStatus::READY,
        OmopVocabularyVersionStatus::ACTIVATING,
        OmopVocabularyVersionStatus::ACTIVE,
        OmopVocabularyVersionStatus::ARCHIVED,
    ];

    public function present(OmopVocabularyVersion $version): array
    {
        $base = $version->baseVersion();

        return [
            'id' => $version->id,
            'label' => $version->label,
            'status' => $version->status->value,
            'phase' => $this->phase($version),
            'mode' => $version->mode?->value,
            'source' => $version->source->value,
            'is_active' => $version->status === OmopVocabularyVersionStatus::ACTIVE,
            'cdm_version' => $version->cdm_version,
            'athena_release' => $version->athena_release,
            'database_name' => $version->database_name,
            'base_version' => $base === null ? null : ['id' => $base->id, 'label' => $base->label],
            'rerun_of_version_id' => $version->rerun_of_version_id,
            'compared_to_version_id' => $version->compared_to_version_id,
            'options' => $version->options === null ? null : [
                'chunk_size_mb' => round($version->chunkSizeBytes() / self::BYTES_PER_MB, 2),
                'load_concurrency' => $version->options['load_concurrency'] ?? null,
            ],
            'load_method' => $version->load_method?->value,
            'files' => $version->files,
            'row_counts' => $version->row_counts,
            'vocabularies' => $version->vocabularies,
            'delta_summary' => $version->delta_summary === null ? null : array_merge(
                $version->delta_summary,
                ['by_type' => (object) ($version->delta_summary['by_type'] ?? [])]
            ),
            'impact_summary' => $version->impact_summary,
            'unknown_concepts' => $version->status === OmopVocabularyVersionStatus::ACTIVE ? $this->unknownConcepts() : null,
            'warnings' => $version->warnings ?? [],
            'error' => $version->error,
            'created_by' => $this->person($version->creator),
            'activated_by' => $this->person($version->activator),
            'created_at' => $version->created_at?->toIso8601String(),
            'activated_at' => $version->activated_at?->toIso8601String(),
            'deactivated_at' => $version->deactivated_at?->toIso8601String(),
        ];
    }

    public function progress(OmopVocabularyVersion $version): array
    {
        $chunks = OmopVocabularyImportChunk::where('version_id', $version->id)->get();
        $loadChunks = $chunks->where('phase', OmopVocabularyImportPhase::LOAD);
        $copyChunks = $chunks->where('phase', OmopVocabularyImportPhase::COPY);

        $files = array_map(
            fn (array $file) => $this->fileProgress($file, $loadChunks->where('file', $file['name'])),
            $version->recognisedFiles()
        );

        $bytesDone = array_sum(array_column($files, 'bytes_done'));
        $bytesTotal = array_sum(array_column($files, 'bytes_total'));

        return [
            'status' => $version->status->value,
            'phase' => $this->phase($version),
            'percent' => $this->percent($version, $bytesDone, $bytesTotal),
            'bytes_done' => $files === [] ? null : $bytesDone,
            'bytes_total' => $files === [] ? null : $bytesTotal,
            'copy' => $copyChunks->isEmpty() ? null : [
                'chunks_done' => $copyChunks->where('status', OmopVocabularyImportChunkStatus::DONE)->count(),
                'chunks_total' => $copyChunks->count(),
            ],
            'files' => $files,
            'error' => $version->error,
        ];
    }

    public function chunk(OmopVocabularyImportChunk $chunk): array
    {
        $isLoad = $chunk->phase === OmopVocabularyImportPhase::LOAD;

        return [
            'id' => $chunk->id,
            'phase' => $chunk->phase->value,
            'table' => $chunk->table_name,
            'file' => $chunk->file,
            'byte_start' => $isLoad ? $chunk->range_start : null,
            'byte_end' => $isLoad ? $chunk->range_end : null,
            'status' => $chunk->status->value,
            'rows_loaded' => $chunk->rows_loaded,
            'malformed_rows' => $chunk->malformed_rows,
            'malformed_samples' => $chunk->malformed_samples ?? [],
            'attempts' => $chunk->attempts,
            'error' => $chunk->error,
            'started_at' => $chunk->started_at?->toIso8601String(),
            'finished_at' => $chunk->finished_at?->toIso8601String(),
        ];
    }

    public function change(OmopVocabularyConceptChange $change, Collection $replacementNames): array
    {
        return [
            'concept_id' => $change->concept_id,
            'concept_name' => $change->concept_name,
            'vocabulary_id' => $change->vocabulary_id,
            'domain_id' => $change->domain_id,
            'change_type' => $change->change_type,
            'changes' => $change->changes,
            'replacement_concept' => $change->replacement_concept_id === null ? null : [
                'concept_id' => $change->replacement_concept_id,
                'concept_name' => $replacementNames->get($change->replacement_concept_id),
                'relationship_id' => $change->replacement_relationship_id,
            ],
        ];
    }

    public function impact(OmopVocabularyConceptImpact $impact, Collection $collections): array
    {
        return [
            'concept_id' => $impact->concept_id,
            'concept_name' => $impact->concept_name,
            'impact_type' => $impact->impact_type,
            'severity' => $impact->severity,
            'detail' => $impact->detail,
            'ncollections' => $impact->ncollections,
            'collections' => $this->collectionsFor($impact->collection_ids ?? [], $collections),
            'in_concept_sets' => $impact->in_concept_sets,
        ];
    }

    public function unknownConcept(DistributionUnknownConcept $concept, Collection $collections): array
    {
        return [
            'concept_id' => $concept->concept_id,
            'reported_description' => $concept->reported_description,
            'category' => $concept->category,
            'count' => $concept->count,
            'collection' => $this->collectionsFor([$concept->collection_id], $collections)[0] ?? null,
        ];
    }

    private function collectionsFor(array $collectionIds, Collection $collections): array
    {
        return array_values(array_filter(array_map(function ($collectionId) use ($collections) {
            $collection = $collections->get($collectionId);

            return $collection === null ? null : ['pid' => $collection->pid, 'name' => $collection->name];
        }, $collectionIds)));
    }

    private function unknownConcepts(): array
    {
        return [
            'concepts' => DistributionUnknownConcept::distinct()->count('concept_id'),
            'collections' => DistributionUnknownConcept::distinct()->count('collection_id'),
        ];
    }

    private function fileProgress(array $file, Collection $chunks): array
    {
        $done = $chunks->where('status', OmopVocabularyImportChunkStatus::DONE);

        return [
            'name' => $file['name'],
            'table' => $file['table'],
            'bytes_done' => (int) $done->sum(fn (OmopVocabularyImportChunk $chunk) => $chunk->range_end - $chunk->range_start),
            'bytes_total' => (int) $file['size_bytes'],
            'rows_loaded' => (int) $chunks->sum('rows_loaded'),
            'chunks_done' => $done->count(),
            'chunks_total' => $chunks->count(),
            'malformed_rows' => (int) $chunks->sum('malformed_rows'),
            'status' => $this->fileStatus($chunks, $done->count()),
        ];
    }

    private function fileStatus(Collection $chunks, int $doneCount): string
    {
        if ($chunks->contains('status', OmopVocabularyImportChunkStatus::FAILED)) {
            return 'failed';
        }

        if ($chunks->isNotEmpty() && $doneCount === $chunks->count()) {
            return 'done';
        }

        return $doneCount > 0 || $chunks->contains('status', OmopVocabularyImportChunkStatus::RUNNING) ? 'running' : 'pending';
    }

    private function percent(OmopVocabularyVersion $version, int $bytesDone, int $bytesTotal): ?float
    {
        if (in_array($version->status, self::FINISHED_STATUSES, true)) {
            return 100.0;
        }

        return $bytesTotal > 0 ? round($bytesDone / $bytesTotal * 100, 1) : null;
    }

    private function phase(OmopVocabularyVersion $version): ?string
    {
        return $version->status === OmopVocabularyVersionStatus::ACTIVATING ? 'activating' : $version->phase?->value;
    }

    private function person(?Model $person): ?array
    {
        return $person === null ? null : ['id' => $person->getKey(), 'name' => $person->getAttribute('name')];
    }
}
