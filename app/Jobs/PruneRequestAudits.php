<?php

namespace App\Jobs;

use App\Models\RequestAudit;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Laravel\Pennant\Feature;

class PruneRequestAudits implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const FEATURE = 'request-audit-retention';

    private const DELETE_BATCH_SIZE = 10_000;

    public $tries = 1;

    public function handle(): void
    {
        $retentionMonths = (int) config('system.request_audit_retention_months');

        if (! Feature::active(self::FEATURE) || $retentionMonths < 1) {
            return;
        }

        $cutoff = now()->subMonths($retentionMonths);

        do {
            $deleted = RequestAudit::query()
                ->where('created_at', '<', $cutoff)
                ->limit(self::DELETE_BATCH_SIZE)
                ->delete();
        } while ($deleted > 0);
    }
}
