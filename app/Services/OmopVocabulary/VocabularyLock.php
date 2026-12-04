<?php

namespace App\Services\OmopVocabulary;

use Illuminate\Support\Facades\Cache;

class VocabularyLock
{
    public const KEY = 'omop-vocabulary';

    public function run(callable $callback, ?int $waitSeconds = null): mixed
    {
        return Cache::lock(self::KEY, config('omop.versions.lock_seconds'))
            ->block($waitSeconds ?? config('omop.versions.lock_wait_seconds'), $callback);
    }
}
