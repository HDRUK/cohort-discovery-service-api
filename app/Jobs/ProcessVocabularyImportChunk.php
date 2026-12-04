<?php

namespace App\Jobs;

use App\Enums\OmopVocabularyImportChunkStatus;
use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyVersionStatus;
use App\Jobs\Middleware\LimitVocabularyImportConcurrency;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use App\Services\OmopVocabulary\VocabularyBaseCopier;
use App\Services\OmopVocabulary\VocabularyChunkLedger;
use App\Services\OmopVocabulary\VocabularyChunkLoader;
use App\Services\OmopVocabulary\VocabularyDatabaseManager;
use App\Services\OmopVocabulary\VocabularyImportCoordinator;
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

    public function __construct(public int $chunkId, ?OmopVocabularyImportPhase $phase = null)
    {
        if ($phase === OmopVocabularyImportPhase::INDEX) {
            $this->timeout = (int) config('omop.imports.index_timeout_seconds');
        }

        $this->onConnection(config('omop.imports.queue_connection'));
        $this->onQueue(config('omop.imports.queue'));
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(12);
    }

    public function middleware(): array
    {
        return [new LimitVocabularyImportConcurrency()];
    }

    public function handle(
        VocabularyChunkLoader $loader,
        VocabularyBaseCopier $copier,
        VocabularyImportCoordinator $coordinator,
        VocabularyDatabaseManager $manager,
        VocabularyChunkLedger $ledger
    ): void {
        $chunk = OmopVocabularyImportChunk::find($this->chunkId);
        $version = $chunk === null ? null : OmopVocabularyVersion::with('base')->find($chunk->version_id);
        if ($chunk === null || $version === null || $version->status !== OmopVocabularyVersionStatus::IMPORTING) {
            return;
        }

        $started = OmopVocabularyImportChunk::whereKey($chunk->id)
            ->where('status', '!=', OmopVocabularyImportChunkStatus::DONE)
            ->update([
                'status' => OmopVocabularyImportChunkStatus::RUNNING,
                'attempts' => $chunk->attempts + 1,
                'started_at' => now(),
                'error' => null,
            ]);

        if ($started === 1) {
            match ($chunk->phase) {
                OmopVocabularyImportPhase::COPY => $copier->copy($chunk, $version),
                OmopVocabularyImportPhase::INDEX => $this->rebuildIndexes($manager, $ledger, $chunk, $version),
                default => $loader->load($chunk, $version),
            };
        }

        $coordinator->chunkFinished($chunk);
    }

    private function rebuildIndexes(
        VocabularyDatabaseManager $manager,
        VocabularyChunkLedger $ledger,
        OmopVocabularyImportChunk $chunk,
        OmopVocabularyVersion $version
    ): void {
        $manager->addMissingIndexes(
            $version->database_name,
            $chunk->table_name,
            $version->options['deferred_indexes'][$chunk->table_name] ?? []
        );

        $ledger->complete(DB::connection(), $chunk, 0);
    }

    public function failed(Throwable $e): void
    {
        app(VocabularyImportCoordinator::class)->chunkFailed($this->chunkId, $e->getMessage());
    }
}
