<?php

use App\DeploymentSteps\DeploymentStep;
use App\Models\Collection;

return new class () extends DeploymentStep {
    public function handle(): void
    {
        $ids = Collection::query()
            ->where('specimen_enabled', false)
            ->with('latestMetadata')
            ->get()
            ->filter(fn (Collection $collection) => $this->supportsSpecimen($collection->latestMetadata?->bclink))
            ->modelKeys();

        Collection::whereKey($ids)->update(['specimen_enabled' => true]);

        $this->info('Enabled Specimen for '.count($ids).' collection(s) reporting BUNNY 1.7.0 or newer.');
    }

    private function supportsSpecimen(?string $bclink): bool
    {
        // Dev builds report versions like 1.9.9.dev1+g31b6d5aee, so only the leading x.y.z is compared.
        if ($bclink === null || ! preg_match('/^\d+\.\d+\.\d+/', $bclink, $match)) {
            return false;
        }

        return version_compare($match[0], '1.7.0', '>=');
    }
};
