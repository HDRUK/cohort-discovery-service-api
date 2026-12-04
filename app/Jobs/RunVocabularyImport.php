<?php

namespace App\Jobs;

use App\Exceptions\VocabularyImportException;
use App\Models\OmopVocabularyVersion;
use App\Services\OmopVocabulary\VocabularyImportCoordinator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunVocabularyImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $versionId)
    {
        $this->onConnection(config('omop.imports.queue_connection'));
        $this->onQueue(config('omop.imports.queue'));
    }

    public function handle(VocabularyImportCoordinator $coordinator): void
    {
        $version = OmopVocabularyVersion::find($this->versionId);
        if ($version === null) {
            return;
        }

        try {
            $coordinator->run($version);
        } catch (VocabularyImportException $e) {
            $coordinator->fail($this->versionId, $e->getMessage());
        }
    }

    public function failed(Throwable $e): void
    {
        app(VocabularyImportCoordinator::class)->fail($this->versionId, $e->getMessage());
    }
}
