<?php

namespace Tests\Feature;

use App\Models\OmopVocabularyVersion;
use App\Services\Vocabulary\VersionActivator;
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
}
