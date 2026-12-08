<?php

namespace Tests\Feature;

use App\Models\OmopVocabularyVersion;
use App\Services\Vocabulary\VersionActivator;
use App\Services\Vocabulary\VersionDatabases;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsVocabularyVersions;

class OmopVocabularyCommandsTest extends TestCase
{
    use BuildsVocabularyVersions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVocabularyVersions();
        $this->useTempLiveVocabulary();
    }

    public function tearDown(): void
    {
        $this->resetVocabularyVersions();
        $this->dropTempLiveVocabulary();

        parent::tearDown();
    }

    public function test_list_shows_a_version_and_confirms_the_live_schema(): void
    {
        $baseline = app(VersionActivator::class)->ensureBaseline();

        $this->artisan('app:omop-vocabulary-list', ['version' => $baseline->id])
            ->expectsOutputToContain('Baseline')
            ->expectsOutputToContain('Schema: matches')
            ->assertExitCode(0);
    }

    public function test_list_reports_a_missing_primary_key(): void
    {
        $candidate = $this->createReadyVersion(function (string $database) {
            DB::statement("ALTER TABLE `{$database}`.`concept_ancestor` DROP PRIMARY KEY");
        });

        $this->artisan('app:omop-vocabulary-list', ['version' => $candidate->id])
            ->expectsOutputToContain('concept_ancestor: primary key')
            ->assertExitCode(0);
    }

    public function test_activate_command_makes_the_version_live(): void
    {
        $candidate = $this->createReadyVersion();

        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id])
            ->assertExitCode(0);

        $this->assertSame(OmopVocabularyVersion::STATUS_ACTIVE, $candidate->refresh()->getState());

        $this->artisan('app:omop-vocabulary-list')
            ->expectsOutputToContain('Candidate')
            ->expectsOutputToContain('Baseline')
            ->assertExitCode(0);
    }

    public function test_activate_command_refuses_a_version_that_is_already_active(): void
    {
        $candidate = $this->createReadyVersion();
        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id]);

        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id])
            ->expectsOutputToContain('already active')
            ->assertExitCode(1);
    }

    public function test_activate_command_reruns_the_refreshes_for_the_live_version(): void
    {
        $candidate = $this->createReadyVersion();
        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id]);

        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id, '--refresh' => true])
            ->expectsOutputToContain('Refreshed')
            ->assertExitCode(0);
    }

    public function test_refresh_on_a_version_that_is_not_live_is_refused_without_swapping(): void
    {
        $candidate = $this->createReadyVersion(function (string $database) {
            DB::table("{$database}.concept")
                ->where('concept_id', self::SEEDED_CONCEPT_ID)
                ->update(['concept_name' => 'Renamed in the candidate']);
        });

        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id, '--refresh' => true])
            ->expectsOutputToContain("isn't live")
            ->assertExitCode(1);

        $this->assertSame(OmopVocabularyVersion::STATUS_READY, $candidate->refresh()->getState());
        $this->assertSame(self::SEEDED_CONCEPT_NAME, $this->liveConceptName(self::SEEDED_CONCEPT_ID));
    }

    public function test_activate_command_says_another_operation_is_running_when_the_lock_is_held(): void
    {
        $candidate = $this->createReadyVersion();
        config(['omop.versions.lock_wait_seconds' => 1]);
        $lock = Cache::lock(VersionDatabases::LOCK_KEY, 60);
        $lock->get();

        try {
            $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id])
                ->expectsOutputToContain('Another vocabulary import or activation is running')
                ->assertExitCode(1);
        } finally {
            $lock->release();
        }

        $this->assertSame(OmopVocabularyVersion::STATUS_READY, $candidate->refresh()->getState());
    }

    public function test_the_deployment_step_registers_the_live_vocabulary_as_the_baseline_once(): void
    {
        $step = database_path('deployment-steps/2026_12_07_000002_register_omop_vocabulary_baseline.php');

        (require $step)->handle();
        (require $step)->handle();

        $baseline = OmopVocabularyVersion::sole();
        $this->assertSame(OmopVocabularyVersion::SOURCE_BASELINE, $baseline->source);
        $this->assertSame(OmopVocabularyVersion::STATUS_ACTIVE, $baseline->getState());
        $this->assertSame($this->vocabularyDatabases()->liveDatabase(), $baseline->database_name);
    }
}
