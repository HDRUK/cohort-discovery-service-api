<?php

namespace App\Console\Commands;

use App\Models\OmopVocabularyVersion;
use App\Services\OmopVocabulary\OmopSchemaInspector;
use App\Services\OmopVocabulary\VocabularyDatabaseManager;
use Illuminate\Console\Command;

class CheckOmopVocabularySchema extends Command
{
    protected $signature = 'app:omop-vocabulary-check-schema
                            {version? : The ID of a vocabulary version to check instead of the live vocabulary}';

    protected $description = 'Compare vocabulary tables against the schema defined by database/migrations_omop.';

    public function handle(VocabularyDatabaseManager $manager, OmopSchemaInspector $inspector): int
    {
        $database = $manager->liveDatabase();

        if ($this->argument('version') !== null) {
            $version = OmopVocabularyVersion::find($this->argument('version'));

            if ($version?->database_name === null) {
                $this->error("Vocabulary version [{$this->argument('version')}] not found or has no database.");

                return self::FAILURE;
            }

            $database = $version->database_name;
        }

        $differences = $inspector->differences($database);

        if ($differences === []) {
            $this->info("Vocabulary database [{$database}] matches the expected schema.");

            return self::SUCCESS;
        }

        $this->error("Vocabulary database [{$database}] differs from the expected schema:");
        foreach ($differences as $difference) {
            $this->line("  - {$difference}");
        }

        return self::FAILURE;
    }
}
