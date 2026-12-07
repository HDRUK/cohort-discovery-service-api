<?php

namespace App\Services\Vocabulary;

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
        $this->transition($version, OmopVocabularyVersion::STATUS_QUEUED, ['error' => null]);

        RunVocabularyImport::dispatch($version->id);
    }

    public function run(OmopVocabularyVersion $version): void
    {
        $stage = $this->stageToRun($version);
        if (! $version->canTransitionTo($stage)) {
            return;
        }

        $this->transition($version, $stage);

        if ($stage === OmopVocabularyVersion::STATUS_PLANNING) {
            $this->planner->plan($version);
            $this->transition($version->refresh(), OmopVocabularyVersion::STATUS_LOADING);
        } elseif ($stage === OmopVocabularyVersion::STATUS_LOADING) {
            $this->planner->assertStoredFilesImportable($version);
        }

        $this->dispatchStage($version->refresh());
    }

    public function chunkFinished(OmopVocabularyImportChunk $chunk): void
    {
        $this->advanceWhenStageIsDone($chunk->version_id, $chunk->phase);
    }

    public function chunkFailed(int $chunkId, string $message): void
    {
        $chunk = OmopVocabularyImportChunk::find($chunkId);
        if ($chunk === null || $chunk->status === OmopVocabularyImportChunk::STATUS_DONE) {
            return;
        }

        $chunk->update([
            'status' => OmopVocabularyImportChunk::STATUS_FAILED,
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
        $version = OmopVocabularyVersion::find($versionId);

        if ($version !== null && $version->canTransitionTo(OmopVocabularyVersion::STATUS_FAILED)) {
            $this->transition($version, OmopVocabularyVersion::STATUS_FAILED, ['error' => $message]);
        }
    }

    public function retry(OmopVocabularyVersion $version): void
    {
        $version->chunks()
            ->where('status', '!=', OmopVocabularyImportChunk::STATUS_DONE)
            ->update(['status' => OmopVocabularyImportChunk::STATUS_PENDING, 'error' => null]);

        $this->queue($version);
    }

    public function finalise(OmopVocabularyVersion $version): void
    {
        if (! $version->isInState(OmopVocabularyVersion::STATUS_FINALISING)) {
            return;
        }

        $database = $version->database_name;

        $this->transition($version, OmopVocabularyVersion::STATUS_READY, [
            'athena_release' => $this->schema->releaseOf($database) ?? $version->athena_release,
            'row_counts' => $this->schema->rowCounts($database),
            'vocabularies' => $this->vocabularies($database),
            'warnings' => $this->finalWarnings($version),
            'error' => null,
        ]);
    }

    private function stageToRun(OmopVocabularyVersion $version): string
    {
        if (! $version->chunks()->exists()) {
            return OmopVocabularyVersion::STATUS_PLANNING;
        }

        foreach ([OmopVocabularyVersion::STATUS_LOADING, OmopVocabularyVersion::STATUS_INDEXING] as $stage) {
            if ($version->chunks()->where('phase', $stage)->where('status', '!=', OmopVocabularyImportChunk::STATUS_DONE)->exists()) {
                return $stage;
            }
        }

        return OmopVocabularyVersion::STATUS_FINALISING;
    }

    private function dispatchStage(OmopVocabularyVersion $version): void
    {
        $stage = $version->getState();

        if ($stage === OmopVocabularyVersion::STATUS_FINALISING) {
            FinaliseVocabularyVersion::dispatch($version->id);

            return;
        }

        if (! in_array($stage, [OmopVocabularyVersion::STATUS_LOADING, OmopVocabularyVersion::STATUS_INDEXING], true)) {
            return;
        }

        $pending = $version->chunks()
            ->where('phase', $stage)
            ->where('status', OmopVocabularyImportChunk::STATUS_PENDING)
            ->orderBy('id')
            ->pluck('id');

        if ($pending->isEmpty()) {
            $this->advanceWhenStageIsDone($version->id, $stage);

            return;
        }

        foreach ($pending as $chunkId) {
            ProcessVocabularyImportChunk::dispatch($chunkId, $stage);
        }
    }

    private function advanceWhenStageIsDone(int $versionId, string $stage): void
    {
        $unfinished = OmopVocabularyImportChunk::where('version_id', $versionId)
            ->where('phase', $stage)
            ->where('status', '!=', OmopVocabularyImportChunk::STATUS_DONE)
            ->exists();

        $version = OmopVocabularyVersion::findOrFail($versionId);
        if ($unfinished || ! $version->isInState($stage)) {
            return;
        }

        $stages = OmopVocabularyVersion::IMPORT_STAGES;
        $this->transition($version, $stages[array_search($stage, $stages, true) + 1]);
        $this->dispatchStage($version);
    }

    private function transition(OmopVocabularyVersion $version, string $to, array $attributes = []): void
    {
        $from = $version->getState();
        $version->fill($attributes)->transitionTo($to);

        Log::info('OMOP vocabulary version status changed', [
            'version_id' => $version->id,
            'from' => $from,
            'to' => $to,
        ]);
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
        if ($chunk->phase === OmopVocabularyVersion::STATUS_INDEXING) {
            return "Building the indexes on {$chunk->table_name}";
        }

        return "{$chunk->file} (bytes {$chunk->range_start}–{$chunk->range_end})";
    }
}
