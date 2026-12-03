<?php

namespace App\Jobs;

use App\Models\RequestAudit;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\Feature;

class PruneRequestAudits implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const FEATURE = 'request-audit-retention';

    private const DELETE_BATCH_SIZE = 10_000;

    private const BATCHES_PER_RUN = 50;

    public $tries = 3;

    public $backoff = 60;

    public function __construct(public ?int $firstRetainedId = null)
    {
    }

    public function handle(): void
    {
        $retentionMonths = (int) config('system.request_audit_retention_months');

        if (! Feature::active(self::FEATURE) || $retentionMonths < 1) {
            return;
        }

        $firstRetainedId = $this->firstRetainedId ?? $this->findFirstRetainedId(now()->subMonths($retentionMonths));

        if ($firstRetainedId === null) {
            Log::info('[PruneRequestAudits] request_audits is empty, nothing to prune.');

            return;
        }

        for ($batch = 0; $batch < self::BATCHES_PER_RUN; $batch++) {
            $deleted = RequestAudit::query()
                ->where('id', '<', $firstRetainedId)
                ->limit(self::DELETE_BATCH_SIZE)
                ->delete();

            if ($deleted < self::DELETE_BATCH_SIZE) {
                return;
            }
        }

        self::dispatch($firstRetainedId);
    }

    private function findFirstRetainedId(Carbon $cutoff): ?int
    {
        $firstRetainedId = RequestAudit::query()
            ->where('created_at', '>=', $cutoff)
            ->orderBy('id')
            ->value('id');

        if ($firstRetainedId !== null) {
            return $firstRetainedId;
        }

        $highestId = RequestAudit::query()->max('id');

        return $highestId === null ? null : $highestId + 1;
    }
}
