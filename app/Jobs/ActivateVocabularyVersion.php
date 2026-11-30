<?php

namespace App\Jobs;

use App\Services\OmopVocabulary\VocabularyVersionActivator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ActivateVocabularyVersion implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $versionId, public ?int $activatedBy = null)
    {
    }

    public function handle(VocabularyVersionActivator $activator): void
    {
        $activator->activate($this->versionId, $this->activatedBy);
    }
}
