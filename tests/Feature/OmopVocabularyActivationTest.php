<?php

namespace Tests\Feature;

use App\Exceptions\VocabularyActivationException;
use App\Models\Collection;
use App\Models\OmopVocabularyVersion;
use App\Models\Task;
use App\Models\User;
use App\Services\Vocabulary\VersionActivator;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;
use Tests\TestCase;
use Tests\Traits\BuildsVocabularyVersions;

class OmopVocabularyActivationTest extends TestCase
{
    use BuildsVocabularyVersions;

    private const RENAMED = 'Renamed in the candidate release';

    private const LEGACY_LIVE_DATABASE = 'omop-test-full-vocabulary';

    private string $originalName;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVocabularyVersions();
        $this->useTempLiveVocabulary();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('distributions')->truncate();
        DB::table('result_files')->truncate();
        DB::table('tasks')->truncate();
        Collection::truncate();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        Feature::deactivate('distribution-use-central-domain');

        $this->originalName = $this->liveConceptName(self::SEEDED_CONCEPT_ID);
    }

    public function tearDown(): void
    {
        $this->resetVocabularyVersions();
        $this->dropTempLiveVocabulary();

        parent::tearDown();
    }

    public function test_activation_swaps_the_live_vocabulary_and_archives_the_previous_version(): void
    {
        $this->seedDistributionFor(self::SEEDED_CONCEPT_ID);
        $admin = User::factory()->create();
        $candidate = $this->createRenamingCandidate();

        $this->activate($candidate->id, $admin->id);

        $this->assertSame(self::RENAMED, $this->liveConceptName(self::SEEDED_CONCEPT_ID));

        $candidate->refresh();
        $this->assertSame(OmopVocabularyVersion::STATUS_ACTIVE, $candidate->getState());
        $this->assertSame($this->vocabularyDatabases()->liveDatabase(), $candidate->database_name);
        $this->assertSame($admin->id, $candidate->activated_by);
        $this->assertNotNull($candidate->activated_at);

        $baseline = OmopVocabularyVersion::where('source', OmopVocabularyVersion::SOURCE_BASELINE)->sole();
        $this->assertSame(OmopVocabularyVersion::STATUS_ARCHIVED, $baseline->getState());
        $this->assertSame('omop_test_cdm54_v'.$baseline->id, $baseline->database_name);
        $this->assertNotNull($baseline->deactivated_at);
        $this->assertSame(
            $this->originalName,
            DB::table("{$baseline->database_name}.concept")->where('concept_id', self::SEEDED_CONCEPT_ID)->value('concept_name')
        );

        $this->assertSame(
            self::RENAMED,
            DB::table('latest_distributions_materialised')->where('concept_id', self::SEEDED_CONCEPT_ID)->value('concept_name')
        );
    }

    public function test_activation_and_rollback_work_on_a_hyphenated_live_database_with_a_utf8mb3_default(): void
    {
        $this->useTempLiveVocabulary(self::LEGACY_LIVE_DATABASE, 'utf8mb3 COLLATE utf8mb3_general_ci');

        try {
            $this->seedDistributionFor(self::SEEDED_CONCEPT_ID);
            $candidate = $this->createRenamingCandidate();

            $this->activate($candidate->id, null);

            $this->assertSame(self::RENAMED, $this->liveConceptName(self::SEEDED_CONCEPT_ID));
            $this->assertSame(
                self::RENAMED,
                DB::table('latest_distributions_materialised')->where('concept_id', self::SEEDED_CONCEPT_ID)->value('concept_name')
            );

            $baseline = OmopVocabularyVersion::where('source', OmopVocabularyVersion::SOURCE_BASELINE)->sole();
            $this->activate($baseline->id, null);

            $this->assertSame($this->originalName, $this->liveConceptName(self::SEEDED_CONCEPT_ID));
            $this->assertSame(OmopVocabularyVersion::STATUS_ACTIVE, $baseline->refresh()->getState());
            $this->assertSame(self::LEGACY_LIVE_DATABASE, $baseline->database_name);
            $this->assertSame(
                $this->originalName,
                DB::table('latest_distributions_materialised')->where('concept_id', self::SEEDED_CONCEPT_ID)->value('concept_name')
            );
        } finally {
            $this->dropTempLiveVocabulary(self::LEGACY_LIVE_DATABASE);
        }
    }

    public function test_version_databases_are_built_as_utf8mb4_even_when_the_live_connection_uses_utf8mb3(): void
    {
        config([
            'database.connections.omop.charset' => 'utf8mb3',
            'database.connections.omop.collation' => 'utf8mb3_general_ci',
        ]);
        $databases = $this->vocabularyDatabases();
        $database = $databases->newReferenceDatabaseName();

        try {
            $databases->create($database);
            $databases->migrate($database);

            $this->assertSame(
                'utf8mb4_unicode_ci',
                DB::table('information_schema.TABLES')
                    ->where('TABLE_SCHEMA', $database)
                    ->where('TABLE_NAME', 'concept')
                    ->value('TABLE_COLLATION')
            );
        } finally {
            $databases->drop($database);
        }
    }

    public function test_activation_gives_up_instead_of_waiting_behind_a_long_read_of_the_live_vocabulary(): void
    {
        $candidate = $this->createRenamingCandidate();

        config(['database.connections.omop_reader' => config('database.connections.omop')]);
        $reader = DB::connection('omop_reader');
        $reader->beginTransaction();
        $reader->table('concept')->where('concept_id', self::SEEDED_CONCEPT_ID)->value('concept_name');

        try {
            $this->activate($candidate->id, null);
            $this->fail('Activation should have given up waiting for the live vocabulary.');
        } catch (VocabularyActivationException $e) {
            $this->assertStringContainsString('Nothing was swapped', $e->getMessage());
        } finally {
            $reader->rollBack();
            DB::purge('omop_reader');
        }

        $this->assertSame(OmopVocabularyVersion::STATUS_READY, $candidate->refresh()->getState());
        $this->assertSame($this->originalName, $this->liveConceptName(self::SEEDED_CONCEPT_ID));
    }

    public function test_activating_an_archived_version_rolls_back(): void
    {
        $candidate = $this->createRenamingCandidate();
        $this->activate($candidate->id, null);
        $baseline = OmopVocabularyVersion::where('source', OmopVocabularyVersion::SOURCE_BASELINE)->sole();

        $this->activate($baseline->id, null);

        $this->assertSame($this->originalName, $this->liveConceptName(self::SEEDED_CONCEPT_ID));
        $this->assertSame(OmopVocabularyVersion::STATUS_ACTIVE, $baseline->refresh()->getState());

        $candidate->refresh();
        $this->assertSame(OmopVocabularyVersion::STATUS_ARCHIVED, $candidate->getState());
        $this->assertSame(
            self::RENAMED,
            DB::table("{$candidate->database_name}.concept")->where('concept_id', self::SEEDED_CONCEPT_ID)->value('concept_name')
        );
    }

    public function test_activation_is_blocked_when_the_candidate_is_missing_a_table(): void
    {
        $candidate = $this->createRenamingCandidate(
            fn (string $database) => DB::statement("DROP TABLE `{$database}`.`concept_synonym`")
        );

        try {
            $this->activate($candidate->id, null);
            $this->fail('Activation should have been blocked.');
        } catch (VocabularyActivationException $e) {
            $this->assertStringContainsString('concept_synonym', $e->getMessage());
        }

        $this->assertSame($this->originalName, $this->liveConceptName(self::SEEDED_CONCEPT_ID));
        $this->assertSame(OmopVocabularyVersion::STATUS_READY, $candidate->refresh()->getState());
    }

    public function test_activation_is_blocked_when_a_required_table_is_empty(): void
    {
        $candidate = $this->createRenamingCandidate(
            fn (string $database) => DB::statement("TRUNCATE TABLE `{$database}`.`concept_ancestor`")
        );

        try {
            $this->activate($candidate->id, null);
            $this->fail('Activation should have been blocked.');
        } catch (VocabularyActivationException $e) {
            $this->assertStringContainsString('empty (concept_ancestor)', $e->getMessage());
        }

        $this->assertSame($this->originalName, $this->liveConceptName(self::SEEDED_CONCEPT_ID));
        $this->assertSame(OmopVocabularyVersion::STATUS_READY, $candidate->refresh()->getState());
    }

    public function test_activation_is_blocked_when_the_candidate_schema_differs(): void
    {
        $candidate = $this->createRenamingCandidate(
            fn (string $database) => DB::statement("ALTER TABLE `{$database}`.`concept_relationship` DROP PRIMARY KEY")
        );

        $this->expectException(VocabularyActivationException::class);
        $this->expectExceptionMessage('concept_relationship');

        try {
            $this->activate($candidate->id, null);
        } finally {
            $this->assertSame($this->originalName, $this->liveConceptName(self::SEEDED_CONCEPT_ID));
        }
    }

    public function test_activation_is_blocked_when_the_cdm_version_differs(): void
    {
        $candidate = $this->createRenamingCandidate();
        $candidate->update(['cdm_version' => '6.0']);

        $this->expectException(VocabularyActivationException::class);
        $this->expectExceptionMessage('CDM');

        try {
            $this->activate($candidate->id, null);
        } finally {
            $this->assertSame($this->originalName, $this->liveConceptName(self::SEEDED_CONCEPT_ID));
        }
    }

    public function test_activating_the_active_version_again_does_nothing(): void
    {
        $candidate = $this->createRenamingCandidate();
        $this->activate($candidate->id, null);

        $this->activate($candidate->id, null);

        $this->assertSame(self::RENAMED, $this->liveConceptName(self::SEEDED_CONCEPT_ID));
        $this->assertSame(1, OmopVocabularyVersion::whereRelation('modelState.state', 'states.slug', OmopVocabularyVersion::STATUS_ACTIVE)->count());
        $this->assertSame(1, OmopVocabularyVersion::whereRelation('modelState.state', 'states.slug', OmopVocabularyVersion::STATUS_ARCHIVED)->count());
    }

    public function test_baseline_registration_records_the_live_release_once(): void
    {
        DB::connection('omop')->table('vocabulary')->insert([
            'vocabulary_id' => 'None',
            'vocabulary_name' => 'OMOP Standardized Vocabularies',
            'vocabulary_reference' => 'OMOP generated',
            'vocabulary_version' => 'v5.0 27-FEB-26',
            'vocabulary_concept_id' => 44819096,
        ]);

        $activator = app(VersionActivator::class);
        $baseline = $activator->ensureBaseline();
        $again = $activator->ensureBaseline();

        $this->assertSame($baseline->id, $again->id);
        $this->assertSame(1, OmopVocabularyVersion::count());
        $this->assertSame(OmopVocabularyVersion::STATUS_ACTIVE, $baseline->getState());
        $this->assertSame('v5.0 27-FEB-26', $baseline->athena_release);
        $this->assertIsInt($baseline->row_counts['concept']);
    }

    public function test_an_activation_interrupted_before_the_swap_is_undone_and_the_version_can_be_activated_again(): void
    {
        $candidate = $this->createRenamingCandidate();
        app(VersionActivator::class)->ensureBaseline();
        $candidate->setState(OmopVocabularyVersion::STATUS_ACTIVATING);
        $candidate->update(['previous_status' => OmopVocabularyVersion::STATUS_READY]);

        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id])->assertExitCode(0);

        $this->assertSame(self::RENAMED, $this->liveConceptName(self::SEEDED_CONCEPT_ID));
        $this->assertSame(OmopVocabularyVersion::STATUS_ACTIVE, $candidate->refresh()->getState());
        $this->assertSame(
            OmopVocabularyVersion::STATUS_ARCHIVED,
            OmopVocabularyVersion::where('source', OmopVocabularyVersion::SOURCE_BASELINE)->sole()->getState()
        );
    }

    public function test_an_activation_interrupted_after_the_swap_is_finished_when_activation_runs_again(): void
    {
        $this->seedDistributionFor(self::SEEDED_CONCEPT_ID);
        $candidate = $this->createRenamingCandidate();
        $baseline = app(VersionActivator::class)->ensureBaseline();
        $databases = $this->vocabularyDatabases();
        $archive = $databases->databaseNameFor($baseline);
        $databases->create($archive);
        $databases->swap($archive, $candidate->database_name);
        $candidate->setState(OmopVocabularyVersion::STATUS_ACTIVATING);
        $candidate->update(['previous_status' => OmopVocabularyVersion::STATUS_READY]);

        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id])->assertExitCode(0);

        $candidate->refresh();
        $this->assertSame(OmopVocabularyVersion::STATUS_ACTIVE, $candidate->getState());
        $this->assertSame($databases->liveDatabase(), $candidate->database_name);
        $baseline->refresh();
        $this->assertSame(OmopVocabularyVersion::STATUS_ARCHIVED, $baseline->getState());
        $this->assertSame($archive, $baseline->database_name);
        $this->assertSame(
            self::RENAMED,
            DB::table('latest_distributions_materialised')->where('concept_id', self::SEEDED_CONCEPT_ID)->value('concept_name')
        );
    }

    private function activate(int $versionId, ?int $activatedBy): void
    {
        app(VersionActivator::class)->activate($versionId, $activatedBy);
    }

    private function createRenamingCandidate(?callable $alsoMutate = null): OmopVocabularyVersion
    {
        return $this->createReadyVersion(function (string $database) use ($alsoMutate) {
            DB::table("{$database}.concept")
                ->where('concept_id', self::SEEDED_CONCEPT_ID)
                ->update(['concept_name' => self::RENAMED]);

            if ($alsoMutate !== null) {
                $alsoMutate($database);
            }
        });
    }

    private function seedDistributionFor(int $conceptId): void
    {
        $collection = Collection::factory()->create();
        $task = Task::factory()->create(['collection_id' => $collection->id]);

        $resultFileId = DB::table('result_files')->insertGetId([
            'task_id' => $task->id,
            'collection_id' => $collection->id,
            'path' => 'test/path',
            'file_name' => 'code.distribution',
            'status' => 'done',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('distributions')->insert([
            'collection_id' => $collection->id,
            'result_file_id' => $resultFileId,
            'concept_id' => $conceptId,
            'count' => 10,
            'name' => 'CONCEPT',
            'category' => 'Condition',
            'description' => 'Concept description',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
