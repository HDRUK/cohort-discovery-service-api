<?php

namespace App\Jobs;

use App\Services\OmopVocabulary\BaselineVocabularyRegistrar;
use App\Services\OmopVocabulary\VocabularyLock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RegisterBaselineVocabularyVersion implements ShouldQueue
{
    use Queueable;

    public function handle(VocabularyLock $lock, BaselineVocabularyRegistrar $registrar): void
    {
        $lock->run(fn () => $registrar->ensure());
    }
}
