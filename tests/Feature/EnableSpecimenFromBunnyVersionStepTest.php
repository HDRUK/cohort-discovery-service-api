<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\CollectionMetadata;
use Tests\TestCase;

class EnableSpecimenFromBunnyVersionStepTest extends TestCase
{
    private function runStep(): void
    {
        (require database_path('deployment-steps/2026_12_15_000001_enable_specimen_for_bunny_1_7_collections.php'))->handle();
    }

    private function collectionReporting(?string ...$bclinks): Collection
    {
        $collection = Collection::factory()->bunny()->create(['specimen_enabled' => false]);

        foreach ($bclinks as $bclink) {
            CollectionMetadata::create(['collection_id' => $collection->id, 'bclink' => $bclink]);
        }

        return $collection;
    }

    public function test_it_enables_specimen_only_for_collections_whose_latest_bunny_supports_it(): void
    {
        $released = $this->collectionReporting('1.7.0');
        $devBuild = $this->collectionReporting('1.9.9.dev1+g31b6d5aee.d20261102');
        $upgraded = $this->collectionReporting('1.5.0', '1.8.1');
        $tooOld = $this->collectionReporting('1.5.0');
        $devBuildBefore17 = $this->collectionReporting('1.6.1.dev3+g7baa264fe');
        $downgraded = $this->collectionReporting('1.8.1', '1.6.0');
        $noVersion = $this->collectionReporting(null);
        $noMetadata = $this->collectionReporting();

        $this->runStep();

        $this->assertTrue($released->fresh()->specimen_enabled);
        $this->assertTrue($devBuild->fresh()->specimen_enabled);
        $this->assertTrue($upgraded->fresh()->specimen_enabled);
        $this->assertFalse($tooOld->fresh()->specimen_enabled);
        $this->assertFalse($devBuildBefore17->fresh()->specimen_enabled);
        $this->assertFalse($downgraded->fresh()->specimen_enabled);
        $this->assertFalse($noVersion->fresh()->specimen_enabled);
        $this->assertFalse($noMetadata->fresh()->specimen_enabled);
    }

    public function test_it_never_turns_specimen_off(): void
    {
        $alreadyOn = Collection::factory()->bunny()->create(['specimen_enabled' => true]);
        CollectionMetadata::create(['collection_id' => $alreadyOn->id, 'bclink' => '1.5.0']);

        $this->runStep();

        $this->assertTrue($alreadyOn->fresh()->specimen_enabled);
    }
}
