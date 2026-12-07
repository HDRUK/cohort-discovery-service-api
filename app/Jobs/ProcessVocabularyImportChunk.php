<?php

namespace App\Jobs;

use App\Enums\OmopVocabulary\ChunkStatus;
use App\Enums\OmopVocabulary\ImportPhase;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use App\Services\Vocabulary\ChunkLoader;
use App\Services\Vocabulary\ImportCoordinator;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessVocabularyImportChunk implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $maxExceptions = 3;

    public int $backoff = 30;

    public function __construct(public int $chunkId, ?ImportPhase $phase = null)
    {
        if ($phase === ImportPhase::INDEX) {
            $this->timeout = (int) config('omop.imports.index_timeout_seconds');
        }

        $this->onConnection(config('omop.imports.queue_connection'));
        $this->onQueue(config('omop.imports.queue'));
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(12);
    }

    public function handle(ChunkLoader $loader, ImportCoordinator $coordinator): void
    {
        $chunk = OmopVocabularyImportChunk::find($this->chunkId);
        $version = $chunk === null ? null : OmopVocabularyVersion::find($chunk->version_id);
        if ($chunk === null || $version === null || $version->getState() !== OmopVocabularyVersion::STATUS_IMPORTING) {
            return;
        }

        $started = OmopVocabularyImportChunk::whereKey($chunk->id)
            ->where('status', '!=', ChunkStatus::DONE)
            ->update([
                'status' => ChunkStatus::RUNNING,
                'attempts' => DB::raw('attempts + 1'),
                'started_at' => now(),
                'error' => null,
            ]);

        if ($started === 1) {
            $chunk->phase === ImportPhase::INDEX
                ? $loader->rebuildIndexes($chunk, $version)
                : $loader->load($chunk, $version);
        }

        $coordinator->chunkFinished($chunk);
    }

    public function failed(Throwable $e): void
    {
        app(ImportCoordinator::class)->chunkFailed($this->chunkId, $e->getMessage());
    }
}
