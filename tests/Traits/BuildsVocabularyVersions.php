<?php

namespace Tests\Traits;

use App\Enums\OmopVocabularyVersionSource;
use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyVersion;
use App\Services\OmopVocabulary\VocabularyDatabaseManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

trait BuildsVocabularyVersions
{
    protected function useTestVersionDatabasePrefix(): void
    {
        config(['omop.versions.database_prefix' => 'omop_test_']);
    }

    protected function vocabularyManager(): VocabularyDatabaseManager
    {
        return app(VocabularyDatabaseManager::class);
    }

    protected function createReadyVersionFromLive(array $attributes = [], ?callable $mutate = null): OmopVocabularyVersion
    {
        $version = OmopVocabularyVersion::create(array_merge([
            'label' => 'Candidate',
            'source' => OmopVocabularyVersionSource::CLI,
            'status' => OmopVocabularyVersionStatus::READY,
            'cdm_version' => config('omop.cdm_version'),
        ], $attributes));

        $manager = $this->vocabularyManager();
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
        $manager = $this->vocabularyManager();

        foreach ($manager->versionDatabases() as $database) {
            $manager->drop($database);
        }

        DB::table('omop_vocabulary_versions')->delete();
    }

    protected function restoreLiveVocabulary(): void
    {
        Artisan::call('migrate:fresh', [
            '--database' => 'omop',
            '--path' => 'database/migrations_omop',
        ]);

        Artisan::call('db:seed', [
            '--class' => 'MinimalOmopSeeder',
            '--database' => 'omop',
        ]);

        Artisan::call('app:add-full-text-index-to-omop-concepts');
    }
}
