<?php

namespace App\Services\Vocabulary;

use App\Enums\OmopVocabularyImportChunkStatus;
use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyVersionStatus;
use App\Jobs\FinaliseVocabularyVersion;
use App\Jobs\ProcessVocabularyImportChunk;
use App\Jobs\RunVocabularyImport;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use Illuminate\Support\Facades\DB;

class VocabularyImportCoordinator
{
    public function __construct(
        private VocabularyImportPlanner $planner,
        private VocabularyDatabases $databases,
        private VocabularySchema $schema
    ) {
    }

    public function queue(OmopVocabularyVersion $version): void
    {
        $version->transitionTo(OmopVocabularyVersionStatus::QUEUED, ['error' => null]);

        RunVocabularyImport::dispatch($version->id);
    }

    public function run(OmopVocabularyVersion $version): void
    {
        $claimed = OmopVocabularyVersion::whereKey($version->id)
            ->allowedToBecome(OmopVocabularyVersionStatus::IMPORTING)
            ->update(['status' => OmopVocabularyVersionStatus::IMPORTING]);

        if ($claimed !== 1) {
            return;
        }

        $version->refresh();
        if ($version->phase === null || $version->phase === OmopVocabularyImportPhase::PLAN) {
            $version->update(['phase' => OmopVocabularyImportPhase::PLAN]);
            $this->planner->plan($version);
        }

        $this->dispatchPhase($version->refresh());
    }

    public function chunkFinished(OmopVocabularyImportChunk $chunk): void
    {
        $this->advanceWhenPhaseIsDone($chunk->version_id, $chunk->phase);
    }

    public function chunkFailed(int $chunkId, string $message): void
    {
        $chunk = OmopVocabularyImportChunk::find($chunkId);
        if ($chunk === null) {
            return;
        }

        if ($chunk->status !== OmopVocabularyImportChunkStatus::DONE) {
            $chunk->update([
                'status' => OmopVocabularyImportChunkStatus::FAILED,
                'error' => $message,
                'finished_at' => now(),
            ]);
        }

        $this->fail($chunk->version_id, $this->describeChunk($chunk).' failed: '.$message);
    }

    public function fail(int $versionId, string $message): void
    {
        OmopVocabularyVersion::whereKey($versionId)
            ->allowedToBecome(OmopVocabularyVersionStatus::FAILED)
            ->update(['status' => OmopVocabularyVersionStatus::FAILED, 'error' => $message]);
    }

    public function retry(OmopVocabularyVersion $version): void
    {
        $version->chunks()
            ->where('status', '!=', OmopVocabularyImportChunkStatus::DONE)
            ->update(['status' => OmopVocabularyImportChunkStatus::PENDING, 'error' => null]);

        $this->queue($version);
    }

    public function finalise(OmopVocabularyVersion $version): void
    {
        if ($version->status !== OmopVocabularyVersionStatus::IMPORTING || $version->phase !== OmopVocabularyImportPhase::FINALISE) {
            return;
        }

        $database = $version->database_name;

        $version->update([
            'athena_release' => $this->schema->releaseOf($database) ?? $version->athena_release,
            'row_counts' => $this->schema->rowCounts($database),
            'vocabularies' => $this->vocabularies($database),
            'warnings' => $this->finalWarnings($version),
        ]);

        OmopVocabularyVersion::whereKey($version->id)
            ->where('status', OmopVocabularyVersionStatus::IMPORTING)
            ->where('phase', OmopVocabularyImportPhase::FINALISE)
            ->update(['status' => OmopVocabularyVersionStatus::READY, 'phase' => null, 'error' => null]);
    }

    private function dispatchPhase(OmopVocabularyVersion $version): void
    {
        if ($version->status !== OmopVocabularyVersionStatus::IMPORTING || $version->phase === null) {
            return;
        }

        if ($version->phase === OmopVocabularyImportPhase::FINALISE) {
            FinaliseVocabularyVersion::dispatch($version->id);

            return;
        }

        $pending = $version->chunks()
            ->where('phase', $version->phase)
            ->where('status', OmopVocabularyImportChunkStatus::PENDING)
            ->orderBy('id')
            ->pluck('id');

        if ($pending->isEmpty()) {
            $this->advanceWhenPhaseIsDone($version->id, $version->phase);

            return;
        }

        foreach ($pending as $chunkId) {
            ProcessVocabularyImportChunk::dispatch($chunkId, $version->phase);
        }
    }

    private function advanceWhenPhaseIsDone(int $versionId, OmopVocabularyImportPhase $phase): void
    {
        $unfinished = OmopVocabularyImportChunk::where('version_id', $versionId)
            ->where('phase', $phase)
            ->where('status', '!=', OmopVocabularyImportChunkStatus::DONE)
            ->exists();

        if ($unfinished || $phase->next() === null) {
            return;
        }

        $advanced = OmopVocabularyVersion::whereKey($versionId)
            ->where('status', OmopVocabularyVersionStatus::IMPORTING)
            ->where('phase', $phase)
            ->update(['phase' => $phase->next()]);

        if ($advanced === 1) {
            $this->dispatchPhase(OmopVocabularyVersion::findOrFail($versionId));
        }
    }

    private function vocabularies(string $database): array
    {
        $vocabulary = $this->databases->qualified($database, 'vocabulary');
        $concept = $this->databases->qualified($database, 'concept');

        return array_map(fn (object $row) => [
            'vocabulary_id' => $row->vocabulary_id,
            'name' => $row->vocabulary_name,
            'release' => $row->vocabulary_version,
            'concepts' => (int) $row->concepts,
        ], DB::select(
            "SELECT v.vocabulary_id, v.vocabulary_name, v.vocabulary_version, COUNT(c.concept_id) AS concepts
             FROM {$vocabulary} v LEFT JOIN {$concept} c ON c.vocabulary_id = v.vocabulary_id
             GROUP BY v.vocabulary_id, v.vocabulary_name, v.vocabulary_version
             ORDER BY v.vocabulary_id"
        ));
    }

    private function finalWarnings(OmopVocabularyVersion $version): array
    {
        $warnings = array_values(array_filter(
            $version->warnings ?? [],
            fn (array $warning) => ! in_array($warning['code'], ['malformed_rows', 'incomplete_tables'], true)
        ));

        $incomplete = $this->schema->incompleteTablesWarning($version->database_name);
        if ($incomplete !== null) {
            $warnings[] = $incomplete;
        }

        $malformed = (int) $version->chunks()->sum('malformed_rows');
        if ($malformed > 0) {
            $warnings[] = [
                'code' => 'malformed_rows',
                'message' => number_format($malformed).' malformed rows were skipped. Run app:omop-vocabulary-list '
                    .$version->id.' to see samples.',
            ];
        }

        return $warnings;
    }

    private function describeChunk(OmopVocabularyImportChunk $chunk): string
    {
        if ($chunk->phase === OmopVocabularyImportPhase::INDEX) {
            return "Building the indexes on {$chunk->table_name}";
        }

        return "{$chunk->file} (bytes {$chunk->range_start}–{$chunk->range_end})";
    }
}
