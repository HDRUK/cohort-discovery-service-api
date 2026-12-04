<?php

namespace App\Jobs;

use App\Models\OmopVocabularyVersion;
use App\Services\OmopVocabulary\VocabularyImportCoordinator;
use App\Services\OmopVocabulary\VocabularyVersionFinaliser;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class FinaliseVocabularyVersion implements ShouldQueue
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

    public function handle(VocabularyVersionFinaliser $finaliser): void
    {
        $version = OmopVocabularyVersion::find($this->versionId);
        if ($version !== null) {
            $finaliser->finalise($version);
        }
    }

    public function failed(Throwable $e): void
    {
        app(VocabularyImportCoordinator::class)->fail($this->versionId, 'Finalising failed: '.$e->getMessage());
    }
}
