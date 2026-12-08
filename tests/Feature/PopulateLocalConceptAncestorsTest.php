<?php

namespace Tests\Feature;

use App\Jobs\PopulateLocalConceptAncestors;
use App\Models\Collection;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PopulateLocalConceptAncestorsTest extends TestCase
{
    private const PARENT = 441840;

    private const CHILD = 4184252;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('distributions')->truncate();
        DB::table('concept_ancestors')->truncate();
        Collection::truncate();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    public function test_rebuild_drops_edges_the_current_vocabulary_no_longer_has(): void
    {
        $collection = Collection::factory()->create();
        foreach ([self::PARENT, self::CHILD] as $conceptId) {
            DB::table('distributions')->insert([
                'collection_id' => $collection->id,
                'concept_id' => $conceptId,
                'count' => 10,
                'name' => "CONCEPT_{$conceptId}",
                'category' => 'Condition',
                'description' => 'Concept description',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('concept_ancestors')->insert(['parent_concept_id' => 111, 'child_concept_id' => 222]);

        PopulateLocalConceptAncestors::dispatchSync();

        $this->assertDatabaseHas('concept_ancestors', ['parent_concept_id' => self::PARENT, 'child_concept_id' => self::CHILD]);
        $this->assertDatabaseMissing('concept_ancestors', ['parent_concept_id' => 111, 'child_concept_id' => 222]);
    }

    public function test_rebuild_empties_the_table_when_no_distributions_have_concepts(): void
    {
        DB::table('concept_ancestors')->insert(['parent_concept_id' => 111, 'child_concept_id' => 222]);

        PopulateLocalConceptAncestors::dispatchSync();

        $this->assertSame(0, DB::table('concept_ancestors')->count());
    }

    public function test_a_rebuild_waits_for_a_running_rebuild_instead_of_dropping_its_staging_table(): void
    {
        DB::table('concept_ancestors')->insert(['parent_concept_id' => 111, 'child_concept_id' => 222]);
        $running = Cache::lock(PopulateLocalConceptAncestors::LOCK_KEY, 30);
        $running->get();

        $job = new PopulateLocalConceptAncestors();
        $job->lockWaitSeconds = 1;

        try {
            $this->expectException(LockTimeoutException::class);
            $job->handle();
        } finally {
            $running->release();
            $this->assertDatabaseHas('concept_ancestors', ['parent_concept_id' => 111, 'child_concept_id' => 222]);
        }
    }
}
