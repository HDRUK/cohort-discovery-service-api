<?php

namespace Tests\Feature;

use App\Enums\OmopVocabularyVersionSource;
use App\Enums\OmopVocabularyVersionStatus;
use App\Exceptions\VocabularyActivationException;
use App\Jobs\ActivateVocabularyVersion;
use App\Jobs\RefreshLatestDistributionsView;
use App\Models\Collection;
use App\Models\OmopVocabularyVersion;
use App\Models\Task;
use App\Models\User;
use App\Services\OmopVocabulary\BaselineVocabularyRegistrar;
use App\Services\OmopVocabulary\VocabularyLock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;
use Tests\TestCase;
use Tests\Traits\BuildsVocabularyVersions;

class OmopVocabularyActivationTest extends TestCase
{
    use BuildsVocabularyVersions;

    private const CONCEPT_ID = 1075886;

    private const RENAMED = 'Renamed in the candidate release';

    private string $originalName;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTestVersionDatabasePrefix();
        $this->resetVocabularyVersions();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('distributions')->truncate();
        DB::table('result_files')->truncate();
        DB::table('tasks')->truncate();
        Collection::truncate();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        Feature::deactivate('distribution-use-central-domain');

        $this->originalName = $this->liveConceptName(self::CONCEPT_ID);
    }

    public function tearDown(): void
    {
        $this->resetVocabularyVersions();
        $this->restoreLiveVocabulary();

        parent::tearDown();
    }

    public function test_activation_swaps_the_live_vocabulary_and_archives_the_previous_version(): void
    {
        $this->seedDistributionFor(self::CONCEPT_ID);
        $admin = User::factory()->create();
        $candidate = $this->createRenamingCandidate();

        ActivateVocabularyVersion::dispatchSync($candidate->id, $admin->id);

        $this->assertSame(self::RENAMED, $this->liveConceptName(self::CONCEPT_ID));

        $candidate->refresh();
        $this->assertSame(OmopVocabularyVersionStatus::ACTIVE, $candidate->status);
        $this->assertSame($this->vocabularyManager()->liveDatabase(), $candidate->database_name);
        $this->assertSame($admin->id, $candidate->activated_by);
        $this->assertNotNull($candidate->activated_at);

        $baseline = OmopVocabularyVersion::where('source', OmopVocabularyVersionSource::BASELINE)->sole();
        $this->assertSame(OmopVocabularyVersionStatus::ARCHIVED, $baseline->status);
        $this->assertSame('omop_test_cdm54_v'.$baseline->id, $baseline->database_name);
        $this->assertNotNull($baseline->deactivated_at);
        $this->assertSame(
            $this->originalName,
            DB::table("{$baseline->database_name}.concept")->where('concept_id', self::CONCEPT_ID)->value('concept_name')
        );

        $this->assertSame(
            self::RENAMED,
            DB::table('latest_distributions_materialised')->where('concept_id', self::CONCEPT_ID)->value('concept_name')
        );
    }

    public function test_activating_an_archived_version_rolls_back(): void
    {
        $candidate = $this->createRenamingCandidate();
        ActivateVocabularyVersion::dispatchSync($candidate->id, null);
        $baseline = OmopVocabularyVersion::where('source', OmopVocabularyVersionSource::BASELINE)->sole();

        ActivateVocabularyVersion::dispatchSync($baseline->id, null);

        $this->assertSame($this->originalName, $this->liveConceptName(self::CONCEPT_ID));
        $this->assertSame(OmopVocabularyVersionStatus::ACTIVE, $baseline->refresh()->status);

        $candidate->refresh();
        $this->assertSame(OmopVocabularyVersionStatus::ARCHIVED, $candidate->status);
        $this->assertSame(
            self::RENAMED,
            DB::table("{$candidate->database_name}.concept")->where('concept_id', self::CONCEPT_ID)->value('concept_name')
        );
    }

    public function test_activation_is_blocked_when_the_candidate_is_missing_a_table(): void
    {
        $candidate = $this->createRenamingCandidate(
            fn (string $database) => DB::statement("DROP TABLE `{$database}`.`concept_synonym`")
        );

        try {
            ActivateVocabularyVersion::dispatchSync($candidate->id, null);
            $this->fail('Activation should have been blocked.');
        } catch (VocabularyActivationException $e) {
            $this->assertStringContainsString('concept_synonym', $e->getMessage());
        }

        $this->assertSame($this->originalName, $this->liveConceptName(self::CONCEPT_ID));
        $this->assertSame(OmopVocabularyVersionStatus::READY, $candidate->refresh()->status);
    }

    public function test_activation_is_blocked_when_the_candidate_schema_differs(): void
    {
        $candidate = $this->createRenamingCandidate(
            fn (string $database) => DB::statement("ALTER TABLE `{$database}`.`concept_relationship` DROP PRIMARY KEY")
        );

        $this->expectException(VocabularyActivationException::class);
        $this->expectExceptionMessage('concept_relationship');

        try {
            ActivateVocabularyVersion::dispatchSync($candidate->id, null);
        } finally {
            $this->assertSame($this->originalName, $this->liveConceptName(self::CONCEPT_ID));
        }
    }

    public function test_activation_is_blocked_when_the_cdm_version_differs(): void
    {
        $candidate = $this->createRenamingCandidate();
        $candidate->update(['cdm_version' => '6.0']);

        $this->expectException(VocabularyActivationException::class);
        $this->expectExceptionMessage('CDM');

        try {
            ActivateVocabularyVersion::dispatchSync($candidate->id, null);
        } finally {
            $this->assertSame($this->originalName, $this->liveConceptName(self::CONCEPT_ID));
        }
    }

    public function test_activating_the_active_version_again_does_nothing(): void
    {
        $candidate = $this->createRenamingCandidate();
        ActivateVocabularyVersion::dispatchSync($candidate->id, null);

        ActivateVocabularyVersion::dispatchSync($candidate->id, null);

        $this->assertSame(self::RENAMED, $this->liveConceptName(self::CONCEPT_ID));
        $this->assertSame(1, OmopVocabularyVersion::where('status', OmopVocabularyVersionStatus::ACTIVE)->count());
        $this->assertSame(1, OmopVocabularyVersion::where('status', OmopVocabularyVersionStatus::ARCHIVED)->count());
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

        $registrar = app(BaselineVocabularyRegistrar::class);
        $baseline = $registrar->ensure();
        $again = $registrar->ensure();

        $this->assertSame($baseline->id, $again->id);
        $this->assertSame(1, OmopVocabularyVersion::count());
        $this->assertSame(OmopVocabularyVersionStatus::ACTIVE, $baseline->status);
        $this->assertSame('v5.0 27-FEB-26', $baseline->athena_release);
        $this->assertSame(
            DB::connection('omop')->table('concept')->count(),
            $baseline->row_counts['concept']
        );
    }

    public function test_distribution_refresh_waits_for_the_vocabulary_lock(): void
    {
        $this->seedDistributionFor(self::CONCEPT_ID);
        DB::table('latest_distributions_materialised')->truncate();
        config(['omop.versions.lock_wait_seconds' => 1]);

        $lock = Cache::lock(VocabularyLock::KEY, 30);
        $lock->get();

        try {
            $this->expectException(LockTimeoutException::class);
            RefreshLatestDistributionsView::dispatchSync();
        } finally {
            $lock->release();
            $this->assertSame(0, DB::table('latest_distributions_materialised')->count());
        }
    }

    private function createRenamingCandidate(?callable $alsoMutate = null): OmopVocabularyVersion
    {
        return $this->createReadyVersionFromLive([], function (string $database) use ($alsoMutate) {
            DB::table("{$database}.concept")
                ->where('concept_id', self::CONCEPT_ID)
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
