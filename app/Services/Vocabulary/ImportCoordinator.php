<?php

namespace App\Services\Vocabulary;

use App\Enums\OmopVocabulary\ChunkStatus;
use App\Enums\OmopVocabulary\ImportPhase;
use App\Jobs\FinaliseVocabularyVersion;
use App\Jobs\ProcessVocabularyImportChunk;
use App\Jobs\RunVocabularyImport;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ImportCoordinator
{
    public function __construct(
        private ImportPlanner $planner,
        private VersionDatabases $databases,
        private SchemaInspector $schema
    ) {
    }

    public function queue(OmopVocabularyVersion $version): void
    {
        $version->moveTo(OmopVocabularyVersion::STATUS_QUEUED, ['error' => null]);

        RunVocabularyImport::dispatch($version->id);
    }

    public function run(OmopVocabularyVersion $version): void
    {
        if (! $version->moveToIfAllowed(OmopVocabularyVersion::STATUS_IMPORTING)) {
            return;
        }

        if ($version->phase === null || $version->phase === ImportPhase::PLAN) {
            $version->update(['phase' => ImportPhase::PLAN]);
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
        if ($chunk === null || $chunk->status === ChunkStatus::DONE) {
            return;
        }

        $chunk->update([
            'status' => ChunkStatus::FAILED,
            'error' => $message,
            'finished_at' => now(),
        ]);

        Log::error('OMOP vocabulary import chunk failed', [
            'version_id' => $chunk->version_id,
            'chunk_id' => $chunk->id,
            'chunk' => $this->describeChunk($chunk),
            'attempts' => $chunk->attempts,
            'error' => $message,
        ]);

        $this->fail($chunk->version_id, $this->describeChunk($chunk).' failed: '.$message);
    }

    public function fail(int $versionId, string $message): void
    {
        OmopVocabularyVersion::find($versionId)?->moveToIfAllowed(OmopVocabularyVersion::STATUS_FAILED, ['error' => $message]);
    }

    public function retry(OmopVocabularyVersion $version): void
    {
        $version->chunks()
            ->where('status', '!=', ChunkStatus::DONE)
            ->update(['status' => ChunkStatus::PENDING, 'error' => null]);

        $this->queue($version);
    }

    public function finalise(OmopVocabularyVersion $version): void
    {
        if ($version->getState() !== OmopVocabularyVersion::STATUS_IMPORTING || $version->phase !== ImportPhase::FINALISE) {
            return;
        }

        $database = $version->database_name;

        $version->update([
            'athena_release' => $this->schema->releaseOf($database) ?? $version->athena_release,
            'row_counts' => $this->schema->rowCounts($database),
            'vocabularies' => $this->vocabularies($database),
            'warnings' => $this->finalWarnings($version),
        ]);

        $version->moveToIfAllowed(
            OmopVocabularyVersion::STATUS_READY,
            ['phase' => null, 'error' => null],
            fn (OmopVocabularyVersion $locked) => $locked->phase === ImportPhase::FINALISE
        );
    }

    private function dispatchPhase(OmopVocabularyVersion $version): void
    {
        if ($version->getState() !== OmopVocabularyVersion::STATUS_IMPORTING || $version->phase === null) {
            return;
        }

        if ($version->phase === ImportPhase::FINALISE) {
            FinaliseVocabularyVersion::dispatch($version->id);

            return;
        }

        $pending = $version->chunks()
            ->where('phase', $version->phase)
            ->where('status', ChunkStatus::PENDING)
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

    private function advanceWhenPhaseIsDone(int $versionId, ImportPhase $phase): void
    {
        $unfinished = OmopVocabularyImportChunk::where('version_id', $versionId)
            ->where('phase', $phase)
            ->where('status', '!=', ChunkStatus::DONE)
            ->exists();

        if ($unfinished || $phase->next() === null) {
            return;
        }

        $version = OmopVocabularyVersion::findOrFail($versionId);
        $advanced = $version->whileLocked(function (OmopVocabularyVersion $locked) use ($phase) {
            if ($locked->getState() !== OmopVocabularyVersion::STATUS_IMPORTING || $locked->phase !== $phase) {
                return false;
            }

            $locked->update(['phase' => $phase->next()]);

            return true;
        });

        if ($advanced) {
            Log::info('OMOP vocabulary import moved to the next phase', [
                'version_id' => $versionId,
                'from' => $phase->value,
                'to' => $phase->next()->value,
            ]);

            $this->dispatchPhase($version->refresh());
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
        if ($chunk->phase === ImportPhase::INDEX) {
            return "Building the indexes on {$chunk->table_name}";
        }

        return "{$chunk->file} (bytes {$chunk->range_start}–{$chunk->range_end})";
    }
}
