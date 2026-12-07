<?php

namespace Tests\Traits;

use App\Enums\OmopVocabulary\VersionSource;
use App\Models\OmopVocabularyVersion;
use App\Services\Vocabulary\VersionDatabases;
use Database\Seeders\StateSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

trait BuildsVocabularyVersions
{
    protected const SEEDED_CONCEPT_ID = 9900101;

    protected const SEEDED_CONCEPT_NAME = 'Example finding';

    private static string $tempLiveDatabase = 'omop_test_live';

    private static string $seedingConnection = 'omop_test_seeding';

    private ?string $seededLiveDatabase = null;

    protected function vocabularyDatabases(): VersionDatabases
    {
        return app(VersionDatabases::class);
    }

    protected function useTempLiveVocabulary(
        ?string $database = null,
        string $charset = 'utf8mb4 COLLATE utf8mb4_unicode_ci'
    ): void {
        $this->seededLiveDatabase ??= config('database.connections.omop.database');
        $database ??= self::$tempLiveDatabase;

        $this->createSimpleVocabulary($database, $charset);
        $this->pointLiveVocabularyAt($database);
    }

    protected function dropTempLiveVocabulary(?string $database = null): void
    {
        DB::statement('DROP DATABASE IF EXISTS `'.($database ?? self::$tempLiveDatabase).'`');

        if ($this->seededLiveDatabase !== null) {
            $this->pointLiveVocabularyAt($this->seededLiveDatabase);
        }
    }

    protected function createReadyVersion(?callable $mutate = null): OmopVocabularyVersion
    {
        $version = OmopVocabularyVersion::create([
            'label' => 'Candidate',
            'source' => VersionSource::CLI,
            'cdm_version' => config('omop.cdm_version'),
        ]);
        $version->setState(OmopVocabularyVersion::STATUS_READY);

        $database = $this->vocabularyDatabases()->databaseNameFor($version);
        $this->createSimpleVocabulary($database);
        $version->update(['database_name' => $database]);

        if ($mutate !== null) {
            $mutate($database);
        }

        return $version->refresh();
    }

    protected function liveConceptName(int $conceptId): ?string
    {
        return DB::connection('omop')->table('concept')->where('concept_id', $conceptId)->value('concept_name');
    }

    protected function resetVocabularyVersions(): void
    {
        $databases = $this->vocabularyDatabases();

        foreach ($databases->versionDatabases() as $database) {
            $databases->drop($database);
        }

        DB::table('model_states')->where('stateable_type', OmopVocabularyVersion::class)->delete();
        DB::table('omop_vocabulary_versions')->delete();
        $this->seed(StateSeeder::class);
    }

    protected function pointLiveVocabularyAt(string $database): void
    {
        config(['database.connections.omop.database' => $database]);
        DB::purge('omop');
    }

    private function createSimpleVocabulary(string $database, string $charset = 'utf8mb4 COLLATE utf8mb4_unicode_ci'): void
    {
        DB::statement("DROP DATABASE IF EXISTS `{$database}`");
        DB::statement("CREATE DATABASE `{$database}` CHARACTER SET {$charset}");

        config(['database.connections.'.self::$seedingConnection => array_merge(
            config('database.connections.omop'),
            ['url' => null, 'database' => $database]
        )]);

        Artisan::call('migrate', [
            '--database' => self::$seedingConnection,
            '--path' => 'database/migrations_omop',
            '--force' => true,
        ]);

        $seeding = DB::connection(self::$seedingConnection);
        $seeding->table('concept')->insert([
            $this->concept(self::SEEDED_CONCEPT_ID, self::SEEDED_CONCEPT_NAME),
            $this->concept(9900102, 'Child finding'),
        ]);
        $seeding->table('concept_ancestor')->insert([
            $this->ancestor(self::SEEDED_CONCEPT_ID, self::SEEDED_CONCEPT_ID, 0),
            $this->ancestor(self::SEEDED_CONCEPT_ID, 9900102, 1),
            $this->ancestor(9900102, 9900102, 0),
        ]);

        DB::purge(self::$seedingConnection);
    }

    private function concept(int $id, string $name): array
    {
        return [
            'concept_id' => $id,
            'concept_name' => $name,
            'domain_id' => 'Condition',
            'vocabulary_id' => 'SNOMED',
            'concept_class_id' => 'Clinical Finding',
            'standard_concept' => 'S',
            'concept_code' => 'EX'.$id,
            'valid_start_date' => '2020-01-01',
            'valid_end_date' => '2099-12-31',
            'invalid_reason' => null,
        ];
    }

    private function ancestor(int $ancestorId, int $descendantId, int $levels): array
    {
        return [
            'ancestor_concept_id' => $ancestorId,
            'descendant_concept_id' => $descendantId,
            'min_levels_of_separation' => $levels,
            'max_levels_of_separation' => $levels,
        ];
    }
}
