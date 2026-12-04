<?php

namespace App\Jobs\Middleware;

use Closure;
use Illuminate\Support\Facades\Cache;

class LimitVocabularyImportConcurrency
{
    private const SLOT_GRACE_SECONDS = 60;

    private const RELEASE_DELAY_SECONDS = 15;

    public function handle(object $job, Closure $next): void
    {
        if (config('omop.imports.queue_connection') === 'sync') {
            $next($job);

            return;
        }

        $slots = max(1, (int) config('omop.imports.load_concurrency'));

        for ($slot = 0; $slot < $slots; $slot++) {
            $lock = Cache::lock("omop-vocabulary-import-slot-{$slot}", $job->timeout + self::SLOT_GRACE_SECONDS);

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
