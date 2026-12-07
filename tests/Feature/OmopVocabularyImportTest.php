<?php

namespace Tests\Feature;

use App\Enums\OmopVocabularyImportChunkStatus;
use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyLoadMethod;
use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use App\Services\Vocabulary\AthenaFiles;
use App\Services\Vocabulary\VocabularyChunkLoader;
use App\Services\Vocabulary\VocabularyDatabases;
use App\Services\Vocabulary\VocabularyImportCoordinator;
use App\Services\Vocabulary\VocabularySchema;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\BuildsVocabularyVersions;
use Tests\Traits\WritesAthenaFiles;
use Throwable;

class OmopVocabularyImportTest extends TestCase
{
    use BuildsVocabularyVersions;
    use WritesAthenaFiles;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTestVersionDatabasePrefix();
        $this->resetVocabularyVersions();
        $this->fakeImportDisk();
    }

    public function tearDown(): void
    {
        $this->resetVocabularyVersions();

        parent::tearDown();
    }

    public static function loadMethods(): array
    {
        return [
            'bulk' => [OmopVocabularyLoadMethod::BULK],
            'stream' => [OmopVocabularyLoadMethod::STREAM],
        ];
    }

    #[DataProvider('loadMethods')]
    public function test_a_fresh_import_builds_a_ready_version_without_touching_live(OmopVocabularyLoadMethod $method): void
    {
        config(['omop.imports.load_method' => $method->value]);
        $liveConcepts = DB::connection('omop')->table('concept')->count();

        $version = $this->import($this->athenaFiles());

        $this->assertSame(OmopVocabularyVersionStatus::READY, $version->status);
        $this->assertNull($version->phase);
        $this->assertSame($method, $version->load_method);
        $this->assertSame('v5.0 27-FEB-26', $version->athena_release);
        $this->assertSame(5, $version->row_counts['concept']);
        $this->assertSame(3, $version->row_counts['concept_ancestor']);
        $this->assertSame(2, $version->row_counts['concept_synonym']);
        $this->assertSame(1, $version->row_counts['drug_strength']);
        $this->assertEquals(
            ['vocabulary_id' => 'TestVocab', 'name' => 'Test vocabulary', 'release' => 'TestVocab 2026-02-01', 'concepts' => 5],
            collect($version->vocabularies)->firstWhere('vocabulary_id', 'TestVocab')
        );
        $this->assertSame([], app(VocabularySchema::class)->differences($version->database_name));
        $this->assertSame($liveConcepts, DB::connection('omop')->table('concept')->count());
    }

    #[DataProvider('loadMethods')]
    public function test_names_containing_double_quotes_load_intact(OmopVocabularyLoadMethod $method): void
    {
        config(['omop.imports.load_method' => $method->value]);

        $version = $this->import($this->athenaFiles());

        $this->assertSame('Finding with "quoted" text', $this->versionValue($version, 'concept', 'concept_name', ['concept_id' => 9900102]));
        $this->assertSame('Another "quoted" synonym', $this->versionValue($version, 'concept_synonym', 'concept_synonym_name', ['concept_id' => 9900102]));
    }

    #[DataProvider('loadMethods')]
    public function test_empty_fields_load_as_null(OmopVocabularyLoadMethod $method): void
    {
        config(['omop.imports.load_method' => $method->value]);

        $version = $this->import($this->athenaFiles());

        $this->assertNull($this->versionValue($version, 'drug_strength', 'amount_value', ['drug_concept_id' => 9900201]));
        $this->assertSame(8576, (int) $this->versionValue($version, 'drug_strength', 'amount_unit_concept_id', ['drug_concept_id' => 9900201]));
        $this->assertNull($this->versionValue($version, 'concept', 'standard_concept', ['concept_id' => 9900103]));
        $this->assertNull($this->versionValue($version, 'concept', 'invalid_reason', ['concept_id' => 9900101]));
    }

    #[DataProvider('loadMethods')]
    public function test_every_row_loads_exactly_once_whatever_the_chunk_size(OmopVocabularyLoadMethod $method): void
    {
        config(['omop.imports.load_method' => $method->value]);

        foreach ([3, 41, 1048576] as $chunkSizeBytes) {
            $version = $this->import($this->athenaFiles(), chunkSizeBytes: $chunkSizeBytes);

            $this->assertSame(OmopVocabularyVersionStatus::READY, $version->status, "chunk size {$chunkSizeBytes}");
            $this->assertSame(
                [9900101, 9900102, 9900103, 9900104, 9900105],
                DB::table("{$version->database_name}.concept")->orderBy('concept_id')->pluck('concept_id')->map(fn ($id) => (int) $id)->all(),
                "chunk size {$chunkSizeBytes}"
            );
            $this->assertSame(3, $version->row_counts['concept_ancestor'], "chunk size {$chunkSizeBytes}");
            $this->assertSame(2, $version->row_counts['concept_synonym'], "chunk size {$chunkSizeBytes}");
            $this->assertSame(0, (int) $version->chunks()->sum('malformed_rows'), "chunk size {$chunkSizeBytes}");
        }
    }

    public function test_the_index_phase_rebuilds_the_deferred_indexes_and_moves_on(): void
    {
        $version = $this->import($this->athenaFiles());
        $indexChunks = $version->chunks()->where('phase', OmopVocabularyImportPhase::INDEX)->get();

        $this->assertNotEmpty($version->options['deferred_indexes']);
        $this->assertCount(count($version->options['deferred_indexes']), $indexChunks);
        $this->assertSame(
            [OmopVocabularyImportChunkStatus::DONE],
            $indexChunks->pluck('status')->unique()->values()->all()
        );
        $this->assertNotContains(null, $indexChunks->pluck('finished_at')->all());
        $this->assertSame(OmopVocabularyVersionStatus::READY, $version->status);
        $this->assertSame([], app(VocabularySchema::class)->differences($version->database_name));
    }

    public function test_malformed_rows_are_counted_and_sampled(): void
    {
        $files = $this->athenaFiles();
        $files['CONCEPT.csv'] .= "9900199\tA row with too few columns\n";

        $version = $this->import($files);

        $this->assertSame(OmopVocabularyVersionStatus::READY, $version->status);
        $this->assertSame(5, $version->row_counts['concept']);
        $chunk = $version->chunks()->where('file', 'CONCEPT.csv')->first();
        $this->assertSame(1, $chunk->malformed_rows);
        $this->assertSame(["9900199\tA row with too few columns"], $chunk->malformed_samples);
        $this->assertContains('malformed_rows', array_column($version->warnings, 'code'));
    }

    public function test_a_file_with_every_line_quoted_is_rejected(): void
    {
        $files = $this->athenaFiles();
        $files['CONCEPT.csv'] = implode("\n", array_map(
            fn (string $line) => '"'.$line.'"',
            explode("\n", rtrim($files['CONCEPT.csv']))
        ))."\n";

        $version = $this->import($files);

        $this->assertSame(OmopVocabularyVersionStatus::FAILED, $version->status);
        $this->assertStringContainsString('CONCEPT.csv has every line wrapped in quotes', $version->error);
        $this->assertNull($version->database_name);
    }

    public function test_a_file_with_the_wrong_columns_is_rejected(): void
    {
        $files = $this->athenaFiles();
        $files['CONCEPT_SYNONYM.csv'] = "concept_id\tconcept_synonym_name\n9900101\tSynonym\n";

        $version = $this->import($files);

        $this->assertSame(OmopVocabularyVersionStatus::FAILED, $version->status);
        $this->assertStringContainsString('CONCEPT_SYNONYM.csv has the wrong columns', $version->error);
    }

    public function test_cpt4_and_other_non_vocabulary_files_are_recorded_as_skipped(): void
    {
        $files = $this->athenaFiles();
        $files['CONCEPT_CPT4.csv'] = "concept_id\tconcept_name\n";
        $files['CONCEPT_METADATA.csv'] = "concept_id\tmetadata_concept_id\n";
        $files['readme.txt'] = "Example readme\n";

        $version = $this->import($files);

        $this->assertSame(OmopVocabularyVersionStatus::READY, $version->status);
        $skipped = collect($version->files)->where('status', 'skipped')->pluck('reason', 'name')->all();
        $this->assertSame([
            'CONCEPT_CPT4.csv' => 'cpt4_not_imported',
            'CONCEPT_METADATA.csv' => 'not_a_vocabulary_table',
            'readme.txt' => 'not_a_csv',
        ], $skipped);
        $this->assertContains('cpt4_skipped', array_column($version->warnings, 'code'));
    }

    public function test_a_chunk_that_has_already_loaded_is_never_loaded_again(): void
    {
        $version = $this->import($this->athenaFiles());
        $chunk = $version->chunks()->where('file', 'CONCEPT.csv')->first();

        app(VocabularyChunkLoader::class)->load($chunk, $version);

        $this->assertSame(5, DB::table("{$version->database_name}.concept")->count());
    }

    public function test_a_duplicate_job_failing_on_a_chunk_that_already_loaded_does_not_fail_the_version(): void
    {
        $version = $this->import($this->athenaFiles());
        $version->update(['status' => OmopVocabularyVersionStatus::IMPORTING, 'phase' => OmopVocabularyImportPhase::LOAD]);
        $chunk = $version->chunks()->where('file', 'CONCEPT.csv')->first();

        app(VocabularyImportCoordinator::class)->chunkFailed($chunk->id, 'Lock wait timeout exceeded');

        $this->assertSame(OmopVocabularyVersionStatus::IMPORTING, $version->refresh()->status);
        $this->assertSame(OmopVocabularyImportChunkStatus::DONE, $chunk->refresh()->status);
    }

    public function test_a_failed_chunk_fails_the_version_and_retry_finishes_it_with_exact_counts(): void
    {
        $this->failLoadingTableOnce('concept_synonym');

        $version = $this->createImport($this->athenaFiles());
        $this->runIgnoringFailure(fn () => app(VocabularyImportCoordinator::class)->queue($version));
        $version->refresh();

        $this->assertSame(OmopVocabularyVersionStatus::FAILED, $version->status);
        $this->assertSame(OmopVocabularyImportPhase::LOAD, $version->phase);
        $this->assertStringContainsString('CONCEPT_SYNONYM.csv (bytes 0–', $version->error);
        $this->assertSame(1, $version->chunks()->where('status', OmopVocabularyImportChunkStatus::FAILED)->count());

        app(VocabularyImportCoordinator::class)->retry($version);
        $version->refresh();

        $this->assertSame(OmopVocabularyVersionStatus::READY, $version->status);
        $this->assertSame(5, $version->row_counts['concept']);
        $this->assertSame(2, $version->row_counts['concept_synonym']);
        $this->assertSame(3, $version->row_counts['concept_ancestor']);
    }

    public function test_resume_finishes_an_import_whose_process_was_killed_without_reloading_anything(): void
    {
        $this->failLoadingTableOnce('concept_synonym');
        $version = $this->createImport($this->athenaFiles());
        $this->runIgnoringFailure(fn () => app(VocabularyImportCoordinator::class)->queue($version));
        $version->refresh()->forceFill(['status' => OmopVocabularyVersionStatus::IMPORTING, 'error' => null])->save();
        $version->chunks()->where('status', OmopVocabularyImportChunkStatus::FAILED)
            ->update(['status' => OmopVocabularyImportChunkStatus::RUNNING, 'error' => null]);

        $this->artisan('app:omop-vocabulary-resume', ['version' => $version->id])
            ->expectsConfirmation('Only resume once the original import process has stopped. Has it?', 'yes')
            ->assertSuccessful();

        $version->refresh();
        $this->assertSame(OmopVocabularyVersionStatus::READY, $version->status);
        $this->assertSame(5, $version->row_counts['concept']);
        $this->assertSame(2, $version->row_counts['concept_synonym']);
    }

    public function test_the_expected_file_columns_match_the_canonical_schema(): void
    {
        $databases = $this->vocabularyDatabases();
        $reference = $databases->newReferenceDatabaseName();
        $databases->create($reference);

        try {
            $databases->migrate($reference);

            foreach (AthenaFiles::COLUMNS as $table => $columns) {
                $this->assertSame($columns, app(VocabularySchema::class)->columnsOf($reference, $table), $table);
            }
        } finally {
            $databases->drop($reference);
        }
    }

    public function test_a_version_database_is_built_in_its_own_database_when_a_database_url_is_configured(): void
    {
        $omop = config('database.connections.omop');
        config(['database.connections.omop.url' => sprintf(
            'mysql://%s:%s@%s:%s/%s',
            rawurlencode($omop['username']),
            rawurlencode((string) $omop['password']),
            $omop['host'],
            $omop['port'],
            rawurlencode($omop['database'])
        )]);
        $databases = $this->vocabularyDatabases();
        $reference = $databases->newReferenceDatabaseName();
        $databases->create($reference);

        try {
            $databases->migrate($reference);

            $this->assertSame([], $databases->missingTablesIn($reference));
        } finally {
            $databases->drop($reference);
        }
    }

    private function versionValue(OmopVocabularyVersion $version, string $table, string $column, array $where): mixed
    {
        return DB::table("{$version->database_name}.{$table}")->where($where)->value($column);
    }

    private function failLoadingTableOnce(string $table): void
    {
        $failed = false;
        $shouldFail = function (OmopVocabularyImportChunk $chunk) use ($table, &$failed): bool {
            if ($failed || $chunk->table_name !== $table) {
                return false;
            }

            return $failed = true;
        };

        $this->app->bind(VocabularyChunkLoader::class, fn ($app) => new class (
            $app->make(AthenaFiles::class),
            $app->make(VocabularyDatabases::class),
            $app->make(VocabularySchema::class),
            $shouldFail
        ) extends VocabularyChunkLoader {
            public function __construct(
                AthenaFiles $athenaFiles,
                VocabularyDatabases $databases,
                VocabularySchema $schema,
                private Closure $shouldFail
            ) {
                parent::__construct($athenaFiles, $databases, $schema);
            }

            public function load(OmopVocabularyImportChunk $chunk, OmopVocabularyVersion $version): void
            {
                if (($this->shouldFail)($chunk)) {
                    throw new RuntimeException('Simulated worker failure');
                }

                parent::load($chunk, $version);
            }
        });
    }

    private function runIgnoringFailure(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable) {
        }
    }
}
