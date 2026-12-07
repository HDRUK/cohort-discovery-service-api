<?php

namespace App\Console\Commands;

use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyVersion;
use App\Services\Vocabulary\VocabularyImportCoordinator;
use Illuminate\Console\Command;
use Throwable;

class ResumeOmopVocabularyImport extends Command
{
    protected $signature = 'app:omop-vocabulary-resume {version : Version whose import stopped or failed}';

    protected $description = 'Resume an OMOP vocabulary import in this process after it failed or its process was killed. Only unfinished work runs again.';

    public function handle(VocabularyImportCoordinator $coordinator): int
    {
        $version = OmopVocabularyVersion::find($this->argument('version'));

        if ($version === null) {
            $this->error("Vocabulary version [{$this->argument('version')}] not found.");

            return self::FAILURE;
        }

        if (! in_array($version->status, [OmopVocabularyVersionStatus::IMPORTING, OmopVocabularyVersionStatus::FAILED], true)) {
            $this->error("Version {$version->id} is {$version->status->value}; only an importing or failed import can be resumed.");

            return self::FAILURE;
        }

        if ($version->status === OmopVocabularyVersionStatus::IMPORTING) {
            if (! $this->confirm('Only resume once the original import process has stopped. Has it?')) {
                return self::FAILURE;
            }

            $version->transitionTo(OmopVocabularyVersionStatus::FAILED, ['error' => 'Import process stopped']);
        }

        $this->info("Resuming version {$version->id} from the {$version->phase?->value} phase.");

        try {
            $coordinator->retry($version->refresh());
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $version->refresh();
        if ($version->status !== OmopVocabularyVersionStatus::READY) {
            $this->error("Version {$version->id} is {$version->status->value}: {$version->error}");

            return self::FAILURE;
        }

        $this->info("Version {$version->id} is ready.");

        return self::SUCCESS;
    }
}
