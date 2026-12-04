<?php

namespace App\Services\OmopVocabulary;

use App\Jobs\AssessVocabularyImpact;
use App\Jobs\ComputeVocabularyDelta;
use App\Jobs\FinaliseVocabularyVersion;
use App\Jobs\ProcessVocabularyImportChunk;
use App\Jobs\RunVocabularyImport;
use App\Models\OmopVocabularyVersion;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Queue;

class VocabularyImportQueue
{
    private const JOB_CLASSES = [
        RunVocabularyImport::class,
        ProcessVocabularyImportChunk::class,
        FinaliseVocabularyVersion::class,
        ComputeVocabularyDelta::class,
        AssessVocabularyImpact::class,
    ];

    public function removeQueuedJobsOf(OmopVocabularyVersion $version): int
    {
        $queue = Queue::connection(config('omop.imports.queue_connection'));
        if (! $queue instanceof RedisQueue) {
            return 0;
        }

        $redis = $queue->getConnection();
        $pendingKey = $queue->getQueue(config('omop.imports.queue'));
        $delayedKey = $pendingKey.':delayed';
        $chunkIds = $version->chunks()->pluck('id')->all();
        $belongsToVersion = fn (string $payload) => $this->belongsTo($payload, $version->id, $chunkIds);

        $removed = 0;
        foreach (array_filter($redis->lrange($pendingKey, 0, -1), $belongsToVersion) as $payload) {
            $removed += $redis->lrem($pendingKey, 0, $payload);
        }
        foreach (array_filter($redis->zrange($delayedKey, 0, -1), $belongsToVersion) as $payload) {
            $removed += $redis->zrem($delayedKey, $payload);
        }

        return $removed;
    }

    private function belongsTo(string $payload, int $versionId, array $chunkIds): bool
    {
        $command = json_decode($payload, true)['data']['command'] ?? null;
        $job = is_string($command) ? unserialize($command, ['allowed_classes' => self::JOB_CLASSES]) : null;

        return match (true) {
            $job instanceof ProcessVocabularyImportChunk => in_array($job->chunkId, $chunkIds, true),
            $job instanceof RunVocabularyImport,
            $job instanceof FinaliseVocabularyVersion,
            $job instanceof ComputeVocabularyDelta,
            $job instanceof AssessVocabularyImpact => $job->versionId === $versionId,
            default => false,
        };
    }
}
