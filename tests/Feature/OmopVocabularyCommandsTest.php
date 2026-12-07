<?php

namespace Tests\Feature;

use App\Enums\OmopVocabularyVersionSource;
use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyVersion;
use App\Services\Vocabulary\VocabularyActivator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use Tests\Traits\BuildsVocabularyVersions;
use Tests\Traits\WritesAthenaFiles;

class OmopVocabularyCommandsTest extends TestCase
{
    use BuildsVocabularyVersions;
    use WritesAthenaFiles;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVocabularyVersions();
        $this->useDisposableLiveVocabulary();
        $this->fakeImportDisk();
    }

    public function tearDown(): void
    {
        $this->resetVocabularyVersions();
        $this->dropDisposableLiveVocabulary();

        parent::tearDown();
    }

    public function test_import_command_registers_the_live_baseline_then_builds_a_ready_version(): void
    {
        $folder = sys_get_temp_dir().'/athena-'.uniqid();
        File::makeDirectory($folder);
        foreach ($this->athenaFiles() as $name => $contents) {
            File::put("{$folder}/{$name}", $contents);
        }

        try {
            $this->artisan('app:import-omop-vocabs', ['path' => $folder, '--label' => 'Athena test'])
                ->expectsOutputToContain('is ready')
                ->assertExitCode(0);
        } finally {
            File::deleteDirectory($folder);
        }

        $baseline = OmopVocabularyVersion::orderBy('id')->first();
        $this->assertSame(OmopVocabularyVersionSource::BASELINE, $baseline->source);
        $this->assertSame(OmopVocabularyVersionStatus::ACTIVE, $baseline->status);

        $imported = OmopVocabularyVersion::where('label', 'Athena test')->sole();
        $this->assertSame(OmopVocabularyVersionStatus::READY, $imported->status);
        $this->assertGreaterThan($baseline->id, $imported->id);
    }

    public function test_list_shows_a_version_and_confirms_the_live_schema(): void
    {
        $baseline = app(VocabularyActivator::class)->ensureBaseline();

        $this->artisan('app:omop-vocabulary-list', ['version' => $baseline->id])
            ->expectsOutputToContain('Baseline')
            ->expectsOutputToContain('Schema: matches')
            ->assertExitCode(0);
    }

    public function test_list_reports_a_missing_primary_key(): void
    {
        $candidate = $this->createReadyVersionFromLive([], function (string $database) {
            DB::statement("ALTER TABLE `{$database}`.`concept_ancestor` DROP PRIMARY KEY");
        });

        $this->artisan('app:omop-vocabulary-list', ['version' => $candidate->id])
            ->expectsOutputToContain('concept_ancestor: primary key')
            ->assertExitCode(0);
    }

    public function test_activate_command_makes_the_version_live(): void
    {
        $candidate = $this->createReadyVersionFromLive();

        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id])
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
        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id]);

        $this->artisan('app:omop-vocabulary-activate', ['version' => $candidate->id])
            ->expectsOutputToContain('already active')
            ->assertExitCode(1);
    }
}
