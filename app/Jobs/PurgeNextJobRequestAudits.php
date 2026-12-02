<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class PurgeNextJobRequestAudits implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const ID_RANGE_SIZE = 10_000;

    private const ID_RANGES_PER_RUN = 50;

    private const NEXTJOB_URI_PATTERN = '/api/v1/task/nextjob/%';

    public $tries = 1;

    public function __construct(public int $fromId, public int $upToId)
    {
    }

    public function handle(): void
    {
        $rangeStart = $this->fromId;

        for ($range = 0; $range < self::ID_RANGES_PER_RUN; $range++) {
            if ($rangeStart > $this->upToId) {
                return;
            }

            $rangeEnd = min($rangeStart + self::ID_RANGE_SIZE - 1, $this->upToId);

            DB::table('request_audits')
                ->whereBetween('id', [$rangeStart, $rangeEnd])
                ->where('uri', 'like', self::NEXTJOB_URI_PATTERN)
                ->delete();

            $rangeStart = $rangeEnd + 1;
        }

        if ($rangeStart <= $this->upToId) {
            self::dispatch($rangeStart, $this->upToId);
        }
    }
}
