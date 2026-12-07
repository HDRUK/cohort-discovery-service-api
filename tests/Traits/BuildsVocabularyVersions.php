<?php

namespace Tests\Traits;

use App\Enums\OmopVocabularyVersionSource;
use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyVersion;
use App\Services\Vocabulary\VocabularyDatabases;
use Illuminate\Support\Facades\DB;

trait BuildsVocabularyVersions
{
    private static string $disposableLiveDatabase = 'omop_test_live';

    private string $seededLiveDatabase;

    protected function vocabularyDatabases(): VocabularyDatabases
    {
        return app(VocabularyDatabases::class);
    }

    protected function createReadyVersionFromLive(array $attributes = [], ?callable $mutate = null): OmopVocabularyVersion
    {
        $version = OmopVocabularyVersion::create(array_merge([
            'label' => 'Candidate',
            'source' => OmopVocabularyVersionSource::CLI,
            'status' => OmopVocabularyVersionStatus::READY,
            'cdm_version' => config('omop.cdm_version'),
        ], $attributes));

        $manager = $this->vocabularyDatabases();
        $database = $manager->databaseNameFor($version);

        $manager->create($database);
        $manager->migrate($database);

        $live = $manager->liveDatabase();
        foreach ($manager->managedTablesIn($live) as $table) {
            DB::statement("INSERT INTO `{$database}`.`{$table}` SELECT * FROM `{$live}`.`{$table}`");
        }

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
        $manager = $this->vocabularyDatabases();

        foreach ($manager->versionDatabases() as $database) {
            $manager->drop($database);
        }

        DB::table('omop_vocabulary_versions')->delete();
    }

    protected function useDisposableLiveVocabulary(): void
    {
        $this->seededLiveDatabase = config('database.connections.omop.database');
        $this->copyVocabularyInto(self::$disposableLiveDatabase, $this->seededLiveDatabase);
        $this->pointLiveVocabularyAt(self::$disposableLiveDatabase);
    }

    protected function dropDisposableLiveVocabulary(): void
    {
        DB::statement('DROP DATABASE IF EXISTS `'.self::$disposableLiveDatabase.'`');
        $this->pointLiveVocabularyAt($this->seededLiveDatabase);
    }

    protected function copyVocabularyInto(string $database, string $from, string $charset = 'utf8mb4 COLLATE utf8mb4_unicode_ci'): void
    {
        DB::statement("DROP DATABASE IF EXISTS `{$database}`");
        DB::statement("CREATE DATABASE `{$database}` CHARACTER SET {$charset}");

        foreach ($this->vocabularyDatabases()->managedTablesIn($from) as $table) {
            DB::statement("CREATE TABLE `{$database}`.`{$table}` LIKE `{$from}`.`{$table}`");
            DB::statement("INSERT INTO `{$database}`.`{$table}` SELECT * FROM `{$from}`.`{$table}`");
        }
    }

    protected function pointLiveVocabularyAt(string $database): void
    {
        config(['database.connections.omop.database' => $database]);
        DB::purge('omop');
    }
}
