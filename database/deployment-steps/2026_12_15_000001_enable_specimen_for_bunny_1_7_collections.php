<?php

use App\DeploymentSteps\DeploymentStep;
use App\Enums\MissingDataTable;
use App\Models\Collection;
use App\Support\BunnyVersion;

return new class () extends DeploymentStep {
    public function handle(): void
    {
        $ids = Collection::query()
            ->where('specimen_enabled', false)
            ->with('latestMetadata')
            ->get()
            ->filter(fn (Collection $collection) => BunnyVersion::supports(
                $collection->latestMetadata?->bclink,
                MissingDataTable::Specimen,
            ) === true)
            ->modelKeys();

        Collection::whereKey($ids)->update(['specimen_enabled' => true]);

        $this->info('Enabled Specimen for '.count($ids).' collection(s) reporting BUNNY 1.7.0 or newer.');
    }
};
