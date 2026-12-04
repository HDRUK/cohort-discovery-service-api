<?php

namespace Tests\Feature;

use App\Enums\OmopVocabularyImportChunkStatus;
use App\Enums\OmopVocabularyImportMode;
use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyLoadMethod;
use App\Enums\OmopVocabularyVersionStatus;
use App\Exceptions\VocabularyActivationException;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use App\Services\OmopVocabulary\OmopSchemaInspector;
use App\Services\OmopVocabulary\VocabularyChunkLedger;
use App\Services\OmopVocabulary\VocabularyChunkLoader;
use App\Services\OmopVocabulary\VocabularyChunkReader;
use App\Services\OmopVocabulary\VocabularyDatabaseManager;
use App\Services\OmopVocabulary\VocabularyFileCatalogue;
use App\Services\OmopVocabulary\VocabularyFileStore;
use App\Services\OmopVocabulary\VocabularyImportCoordinator;
use App\Services\OmopVocabulary\VocabularyVersionActivator;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
            ['vocabulary_id' => 'TestVocab', 'name' => 'Test vocabulary', 'new_release' => 'TestVocab 2026-02-01', 'concepts' => 5, 'dropped' => false],
            collect(collect($version->vocabularies)->firstWhere('vocabulary_id', 'TestVocab'))
                ->only(['vocabulary_id', 'name', 'new_release', 'concepts', 'dropped'])
                ->all()
        );
        $this->assertSame([], app(OmopSchemaInspector::class)->differences($version->database_name));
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
        $this->assertSame([], app(OmopSchemaInspector::class)->differences($version->database_name));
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

    public function test_append_merges_new_rows_onto_its_base_without_deleting_anything(): void
    {
        $base = $this->import($this->athenaFiles());

        $version = $this->import($this->athenaFiles([
            'VOCABULARY.csv' => [
                ['None', 'OMOP Standardized Vocabularies', 'OMOP generated', 'v5.0 27-FEB-26', '44819096'],
                ['ExtraVocab', 'Extra vocabulary', 'Example reference', 'ExtraVocab 2026-02-01', '9900001'],
            ],
            'CONCEPT.csv' => [
                ['9900101', 'Renamed finding', 'Condition', 'TestVocab', 'Clinical Finding', 'S', 'EX101', '20200101', '20991231', ''],
                ['9900301', 'Extra concept', 'Observation', 'ExtraVocab', 'Clinical Finding', 'S', 'XV301', '20200101', '20991231', ''],
            ],
            'CONCEPT_SYNONYM.csv' => [
                ['9900101', 'Example finding synonym', '4180186'],
                ['9900301', 'Extra concept synonym', '4180186'],
            ],
        ]), OmopVocabularyImportMode::APPEND, $base, 41);

        $this->assertSame(OmopVocabularyVersionStatus::READY, $version->status);
        $this->assertSame($base->id, $version->base_version_id);
        $this->assertSame(6, $version->row_counts['concept']);
        $this->assertSame(3, $version->row_counts['concept_synonym']);
        $this->assertSame(3, $version->row_counts['concept_ancestor']);
        $this->assertSame(3, $version->row_counts['vocabulary']);
        $this->assertSame('Renamed finding', $this->versionValue($version, 'concept', 'concept_name', ['concept_id' => 9900101]));
        $this->assertSame('Example finding', $this->versionValue($base->refresh(), 'concept', 'concept_name', ['concept_id' => 9900101]));
        $this->assertNotContains('mixed_release', array_column($version->warnings, 'code'));
        $this->assertContains('base_not_active', array_column($version->warnings, 'code'));
    }

    public function test_append_warns_when_its_files_come_from_a_different_release(): void
    {
        $base = $this->import($this->athenaFiles());

        $version = $this->import($this->athenaFiles([
            'VOCABULARY.csv' => [
                ['None', 'OMOP Standardized Vocabularies', 'OMOP generated', 'v5.0 30-AUG-26', '44819096'],
            ],
        ]), OmopVocabularyImportMode::APPEND, $base);

        $this->assertSame(OmopVocabularyVersionStatus::READY, $version->status);
        $this->assertSame('v5.0 30-AUG-26', $version->athena_release);
        $this->assertContains('mixed_release', array_column($version->warnings, 'code'));
    }

    public function test_a_chunk_that_has_already_loaded_is_never_loaded_again(): void
    {
        $version = $this->import($this->athenaFiles());
        $chunk = $version->chunks()->where('file', 'CONCEPT.csv')->first();

        app(VocabularyChunkLoader::class)->load($chunk, $version);

        $this->assertSame(5, DB::table("{$version->database_name}.concept")->count());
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

        app(VocabularyImportCoordinator::class)->retry($version, 16);
        $version->refresh();

        $this->assertSame(OmopVocabularyVersionStatus::READY, $version->status);
        $this->assertSame(16, $version->options['chunk_size_bytes']);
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

    public function test_cancelling_an_import_drops_its_database_but_keeps_the_uploaded_files(): void
    {
        $this->failLoadingTableOnce('concept_synonym');
        $version = $this->createImport($this->athenaFiles());
        $this->runIgnoringFailure(fn () => app(VocabularyImportCoordinator::class)->queue($version));
        $version->refresh();
        $database = $version->database_name;

        app(VocabularyImportCoordinator::class)->cancel($version);

        $this->assertSame(OmopVocabularyVersionStatus::CANCELLED, $version->refresh()->status);
        $this->assertNull($version->database_name);
        $this->assertNotContains($database, $this->vocabularyManager()->versionDatabases());
        Storage::disk($this->importDisk)->assertExists("{$version->source_prefix}/CONCEPT.csv");
    }

    public function test_cancelling_an_upload_deletes_the_uploaded_files(): void
    {
        $version = $this->createImport($this->athenaFiles());

        app(VocabularyImportCoordinator::class)->cancel($version);

        $this->assertSame(OmopVocabularyVersionStatus::CANCELLED, $version->refresh()->status);
        Storage::disk($this->importDisk)->assertMissing("{$version->source_prefix}/CONCEPT.csv");
    }

    public function test_activation_is_refused_while_an_append_is_copying_its_base(): void
    {
        $candidate = $this->createReadyVersionFromLive();
        $copying = $this->createImport($this->athenaFiles());
        $copying->update(['status' => OmopVocabularyVersionStatus::IMPORTING, 'phase' => OmopVocabularyImportPhase::COPY]);
        $liveConcepts = DB::connection('omop')->table('concept')->count();

        try {
            app(VocabularyVersionActivator::class)->activate($candidate->id, null);
            $this->fail('Activation should have been refused.');
        } catch (VocabularyActivationException $e) {
            $this->assertStringContainsString('copying its base version', $e->getMessage());
        }

        $this->assertSame(OmopVocabularyVersionStatus::READY, $candidate->refresh()->status);
        $this->assertSame($liveConcepts, DB::connection('omop')->table('concept')->count());
    }

    public function test_the_expected_file_columns_match_the_canonical_schema(): void
    {
        $manager = $this->vocabularyManager();
        $reference = $manager->newReferenceDatabaseName();
        $manager->create($reference);

        try {
            $manager->migrate($reference);

            foreach (VocabularyFileCatalogue::COLUMNS as $table => $columns) {
                $this->assertSame($columns, $manager->columnsOf($reference, $table), $table);
            }
        } finally {
            $manager->drop($reference);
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
            $app->make(VocabularyChunkReader::class),
            $app->make(VocabularyFileStore::class),
            $app->make(VocabularyDatabaseManager::class),
            $app->make(VocabularyChunkLedger::class),
            $shouldFail
        ) extends VocabularyChunkLoader {
            public function __construct(
                VocabularyChunkReader $reader,
                VocabularyFileStore $store,
                VocabularyDatabaseManager $manager,
                VocabularyChunkLedger $ledger,
                private Closure $shouldFail
            ) {
                parent::__construct($reader, $store, $manager, $ledger);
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
