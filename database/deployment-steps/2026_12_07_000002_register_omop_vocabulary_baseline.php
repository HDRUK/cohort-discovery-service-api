<?php

use App\DeploymentSteps\DeploymentStep;
use App\Services\Vocabulary\VersionActivator;
use App\Services\Vocabulary\VersionDatabases;
use Illuminate\Support\Facades\Log;

return new class () extends DeploymentStep {
    public function handle(): void
    {
        try {
            $baseline = app(VersionDatabases::class)->exclusively(fn () => app(VersionActivator::class)->ensureBaseline());
        } catch (Throwable $e) {
            Log::warning('Registering the OMOP vocabulary baseline on deploy failed', ['error' => $e->getMessage()]);
            $this->warn("Couldn't register the live vocabulary as the baseline ({$e->getMessage()}). The first import will register it instead.");

            return;
        }

        if ($baseline === null) {
            $this->info('No live vocabulary tables found, so there is no baseline to register yet. The first import will register it.');

            return;
        }

        $this->info(sprintf(
            '%s version %d (%s, release %s).',
            $baseline->wasRecentlyCreated ? 'Registered the live vocabulary as' : 'The live vocabulary is already',
            $baseline->id,
            $baseline->label,
            $baseline->athena_release ?? 'unknown'
        ));
    }
};
