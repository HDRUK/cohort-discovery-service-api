<?php

namespace App\Jobs;

use App\Models\OmopVocabularyVersion;
use App\Services\OmopVocabulary\VocabularyImportCoordinator;
use App\Services\OmopVocabulary\VocabularyDeltaCalculator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ComputeVocabularyDelta implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    public int $backoff = 30;

    public function __construct(public int $versionId)
    {
        $this->onConnection(config('omop.imports.queue_connection'));
        $this->onQueue(config('omop.imports.queue'));
    }

    public function handle(VocabularyDeltaCalculator $service): void
    {
        $version = OmopVocabularyVersion::find($this->versionId);
        if ($version !== null) {
            $service->calculate($version);
        }
    }

    public function failed(Throwable $e): void
    {
        app(VocabularyImportCoordinator::class)->fail($this->versionId, 'Comparing with the live vocabulary failed: '.$e->getMessage());
    }
}
