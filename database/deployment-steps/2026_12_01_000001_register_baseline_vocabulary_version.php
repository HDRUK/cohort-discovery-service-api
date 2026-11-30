<?php

use App\DeploymentSteps\DeploymentStep;
use App\Jobs\RegisterBaselineVocabularyVersion;

return new class () extends DeploymentStep {
    public function handle(): void
    {
        RegisterBaselineVocabularyVersion::dispatch();

        $this->info('Queued registration of the loaded OMOP vocabulary as the baseline version.');
    }
};
