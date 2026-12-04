<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyImportChunkStatus;
use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyVersionStatus;
use App\Jobs\AssessVocabularyImpact;
use App\Jobs\ComputeVocabularyDelta;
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
        private VocabularyDatabaseManager $manager,
        private VocabularyFileStore $store,
        private VocabularyImportQueue $queue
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

    public function completePhase(OmopVocabularyVersion $version, OmopVocabularyImportPhase $phase): void
    {
        $next = $phase->next();

        $updated = OmopVocabularyVersion::whereKey($version->id)
            ->where('status', OmopVocabularyVersionStatus::IMPORTING)
            ->where('phase', $phase)
            ->update($next === null
                ? ['status' => OmopVocabularyVersionStatus::READY, 'phase' => null, 'error' => null]
                : ['phase' => $next]);

        if ($updated === 1 && $next !== null) {
            $this->dispatchPhase(OmopVocabularyVersion::findOrFail($version->id));
        }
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

    public function retry(OmopVocabularyVersion $version, ?int $chunkSizeBytes = null): void
    {
        DB::transaction(function () use ($version, $chunkSizeBytes) {
            if ($chunkSizeBytes !== null) {
                $version->update(['options' => array_merge($version->options ?? [], ['chunk_size_bytes' => $chunkSizeBytes])]);
                $this->resplitUnfinishedLoadChunks($version, $chunkSizeBytes);
            }

            $version->chunks()
                ->where('status', '!=', OmopVocabularyImportChunkStatus::DONE)
                ->update(['status' => OmopVocabularyImportChunkStatus::PENDING, 'error' => null]);
        });

        $this->queue($version);
    }

    public function cancel(OmopVocabularyVersion $version): void
    {
        $wasUploading = $version->status === OmopVocabularyVersionStatus::UPLOADING;

        $version->transitionTo(OmopVocabularyVersionStatus::CANCELLED, ['phase' => null]);

        $this->queue->removeQueuedJobsOf($version);
        $this->dropDatabase($version);

        if ($wasUploading) {
            $this->deleteFilesIfUnshared($version);
        }
    }

    public function delete(OmopVocabularyVersion $version): void
    {
        $this->dropDatabase($version);
        $this->deleteFilesIfUnshared($version);

        $version->delete();
    }

    private function dispatchPhase(OmopVocabularyVersion $version): void
    {
        if ($version->status !== OmopVocabularyVersionStatus::IMPORTING || $version->phase === null) {
            return;
        }

        $phaseJob = match ($version->phase) {
            OmopVocabularyImportPhase::FINALISE => new FinaliseVocabularyVersion($version->id),
            OmopVocabularyImportPhase::DELTA => new ComputeVocabularyDelta($version->id),
            OmopVocabularyImportPhase::IMPACT => new AssessVocabularyImpact($version->id),
            default => null,
        };

        if ($phaseJob !== null) {
            dispatch($phaseJob);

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

    private function resplitUnfinishedLoadChunks(OmopVocabularyVersion $version, int $chunkSizeBytes): void
    {
        $unfinished = OmopVocabularyImportChunk::where('version_id', $version->id)
            ->where('phase', OmopVocabularyImportPhase::LOAD)
            ->where('status', '!=', OmopVocabularyImportChunkStatus::DONE)
            ->get();

        foreach ($unfinished as $chunk) {
            for ($start = (int) $chunk->range_start; $start < $chunk->range_end; $start += $chunkSizeBytes) {
                $version->chunks()->create([
                    'phase' => OmopVocabularyImportPhase::LOAD,
                    'table_name' => $chunk->table_name,
                    'file' => $chunk->file,
                    'range_start' => $start,
                    'range_end' => min($start + $chunkSizeBytes, (int) $chunk->range_end),
                    'status' => OmopVocabularyImportChunkStatus::PENDING,
                ]);
            }

            $chunk->delete();
        }
    }

    private function dropDatabase(OmopVocabularyVersion $version): void
    {
        $database = $version->database_name;
        if ($database === null || $database === $this->manager->liveDatabase()) {
            return;
        }

        $this->manager->stopStatementsOn($database);
        $this->manager->drop($database);
        $version->update(['database_name' => null]);
    }

    private function deleteFilesIfUnshared(OmopVocabularyVersion $version): void
    {
        if ($version->source_prefix === null) {
            return;
        }

        $shared = OmopVocabularyVersion::where('source_prefix', $version->source_prefix)
            ->whereKeyNot($version->id)
            ->exists();

        if (! $shared) {
            $this->store->forDisk($version->source_disk)->deleteDirectory($version->source_prefix);
        }
    }

    private function describeChunk(OmopVocabularyImportChunk $chunk): string
    {
        if ($chunk->phase === OmopVocabularyImportPhase::COPY) {
            return "Copying {$chunk->table_name} from the base version";
        }

        if ($chunk->phase === OmopVocabularyImportPhase::INDEX) {
            return "Building the indexes on {$chunk->table_name}";
        }

        return "{$chunk->file} (bytes {$chunk->range_start}–{$chunk->range_end})";
    }
}
