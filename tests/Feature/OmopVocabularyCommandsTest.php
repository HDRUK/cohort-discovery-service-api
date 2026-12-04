<?php

namespace Tests\Feature;

use App\Enums\OmopVocabularyVersionStatus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsVocabularyVersions;

class OmopVocabularyCommandsTest extends TestCase
{
    use BuildsVocabularyVersions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTestVersionDatabasePrefix();
        $this->resetVocabularyVersions();
    }

    public function tearDown(): void
    {
        $this->resetVocabularyVersions();
        $this->restoreLiveVocabulary();

        parent::tearDown();
    }

    public function test_check_schema_passes_for_the_live_vocabulary(): void
    {
        $this->artisan('app:omop-vocabulary-check-schema')
            ->expectsOutputToContain('matches the expected schema')
            ->assertExitCode(0);
    }

    public function test_check_schema_reports_a_missing_primary_key(): void
    {
        $candidate = $this->createReadyVersionFromLive([], function (string $database) {
            DB::statement("ALTER TABLE `{$database}`.`concept_ancestor` DROP PRIMARY KEY");
        });

        $this->artisan('app:omop-vocabulary-check-schema', ['version' => $candidate->id])
            ->expectsOutputToContain('concept_ancestor: primary key')
            ->assertExitCode(1);
    }

    public function test_activate_command_runs_activation_in_the_foreground(): void
    {
        $candidate = $this->createReadyVersionFromLive();

        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id, '--sync' => true])
            ->assertExitCode(0);

        $this->assertSame(OmopVocabularyVersionStatus::ACTIVE, $candidate->refresh()->status);

        $this->artisan('app:omop-vocabulary-list')
            ->expectsOutputToContain('Candidate')
            ->expectsOutputToContain('Baseline')
            ->assertExitCode(0);
    }

    public function test_activate_command_refuses_a_version_that_is_already_active(): void
    {
        $candidate = $this->createReadyVersionFromLive();
        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id, '--sync' => true]);

        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id, '--sync' => true])
            ->expectsOutputToContain('already active')
            ->assertExitCode(1);
    }
}
