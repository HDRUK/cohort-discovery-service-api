<?php

use App\DeploymentSteps\DeploymentStep;
use App\Jobs\PurgeNextJobRequestAudits;
use Illuminate\Support\Facades\DB;

return new class () extends DeploymentStep {
    public function handle(): void
    {
        $lowestId = DB::table('request_audits')->min('id');
        $highestId = DB::table('request_audits')->max('id');

        if ($lowestId === null) {
            $this->info('No request audits to purge.');

            return;
        }

        PurgeNextJobRequestAudits::dispatch((int) $lowestId, (int) $highestId);

        $this->info("Dispatched PurgeNextJobRequestAudits for request_audits ids {$lowestId} to {$highestId}.");
    }
};
