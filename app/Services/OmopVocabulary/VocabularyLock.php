<?php

namespace App\Services\OmopVocabulary;

use Illuminate\Support\Facades\Cache;

class VocabularyLock
{
    public const KEY = 'omop-vocabulary';

    public function run(callable $callback): mixed
    {
        return Cache::lock(self::KEY, config('omop.versions.lock_seconds'))
            ->block(config('omop.versions.lock_wait_seconds'), $callback);
    }
}
