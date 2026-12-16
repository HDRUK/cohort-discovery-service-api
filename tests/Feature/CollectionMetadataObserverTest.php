<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\CollectionMetadata;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class CollectionMetadataObserverTest extends TestCase
{
    private function collectionWithAllTablesEnabled(): Collection
    {
        return Collection::factory()->bunny()->create([
            'specimen_enabled' => true,
            'location_enabled' => true,
            'death_enabled' => true,
        ]);
    }

    private function reportBunnyVersion(Collection $collection, ?string $bclink): void
    {
        $this->enableObservers();
        CollectionMetadata::create(['collection_id' => $collection->id, 'bclink' => $bclink]);
        $this->disableObservers();
    }

    private function assertFlags(Collection $collection, bool $specimen, bool $location, bool $death): void
    {
        $collection->refresh();
        $this->assertSame($specimen, $collection->specimen_enabled, 'specimen_enabled');
        $this->assertSame($location, $collection->location_enabled, 'location_enabled');
        $this->assertSame($death, $collection->death_enabled, 'death_enabled');
    }

    public function test_it_turns_off_tables_the_reported_bunny_version_cannot_answer(): void
    {
        $tooOldForAll = $this->collectionWithAllTablesEnabled();
        $specimenOnly = $this->collectionWithAllTablesEnabled();
        $noDeath = $this->collectionWithAllTablesEnabled();

        $this->reportBunnyVersion($tooOldForAll, '1.6.0');
        $this->reportBunnyVersion($specimenOnly, '1.7.2');
        $this->reportBunnyVersion($noDeath, '1.8.9.dev2+g31b6d5aee');

        $this->assertFlags($tooOldForAll, specimen: false, location: false, death: false);
        $this->assertFlags($specimenOnly, specimen: true, location: false, death: false);
        $this->assertFlags($noDeath, specimen: true, location: true, death: false);
    }

    public function test_it_leaves_flags_alone_when_the_version_supports_them_or_is_unknown(): void
    {
        $supported = $this->collectionWithAllTablesEnabled();
        $noVersion = $this->collectionWithAllTablesEnabled();
        $unreadable = $this->collectionWithAllTablesEnabled();

        $this->reportBunnyVersion($supported, '1.9.0');
        $this->reportBunnyVersion($noVersion, null);
        $this->reportBunnyVersion($unreadable, 'unknown');

        $this->assertFlags($supported, specimen: true, location: true, death: true);
        $this->assertFlags($noVersion, specimen: true, location: true, death: true);
        $this->assertFlags($unreadable, specimen: true, location: true, death: true);
    }

    public function test_it_never_turns_a_flag_on(): void
    {
        $collection = Collection::factory()->bunny()->create([
            'specimen_enabled' => false,
            'location_enabled' => false,
            'death_enabled' => false,
        ]);

        $this->reportBunnyVersion($collection, '1.9.0');

        $this->assertFlags($collection, specimen: false, location: false, death: false);
    }

    public function test_it_logs_each_flag_it_turns_off(): void
    {
        $collection = Collection::factory()->bunny()->create([
            'specimen_enabled' => false,
            'location_enabled' => true,
            'death_enabled' => true,
        ]);
        Log::spy();

        $this->reportBunnyVersion($collection, '1.8.0');

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message) => str_contains($message, 'death_enabled') && str_contains($message, '1.8.0')
        );
    }
}
