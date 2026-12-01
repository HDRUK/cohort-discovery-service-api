<?php

namespace App\Jobs\Middleware;

use Closure;
use Illuminate\Support\Facades\Cache;

class LimitVocabularyImportConcurrency
{
    private const SLOT_SECONDS = 660;

    private const RELEASE_DELAY_SECONDS = 15;

    public function handle(object $job, Closure $next): void
    {
        if (config('omop.imports.queue_connection') === 'sync') {
            $next($job);

            return;
        }

        $slots = max(1, (int) config('omop.imports.load_concurrency'));

        for ($slot = 0; $slot < $slots; $slot++) {
            $lock = Cache::lock("omop-vocabulary-import-slot-{$slot}", self::SLOT_SECONDS);

            if ($lock->get()) {
                try {
                    $next($job);
                } finally {
                    $lock->release();
                }

                return;
            }
        }

        $job->release(self::RELEASE_DELAY_SECONDS);
    }
}
