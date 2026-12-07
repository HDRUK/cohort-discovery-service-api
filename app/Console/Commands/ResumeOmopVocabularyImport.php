<?php

namespace App\Console\Commands;

use App\Models\OmopVocabularyVersion;
use App\Services\Vocabulary\ImportCoordinator;
use Illuminate\Console\Command;
use Throwable;

class ResumeOmopVocabularyImport extends Command
{
    protected $signature = 'app:omop-vocabulary-resume {version : Version whose import stopped or failed}';

    protected $description = 'Resume an OMOP vocabulary import in this process after it failed or its process was killed. Only unfinished work runs again.';

    public function handle(ImportCoordinator $coordinator): int
    {
        $version = OmopVocabularyVersion::find($this->argument('version'));

        if ($version === null) {
            $this->error("Vocabulary version [{$this->argument('version')}] not found.");

            return self::FAILURE;
        }

        $interruptible = [
            OmopVocabularyVersion::STATUS_UPLOADING,
            OmopVocabularyVersion::STATUS_QUEUED,
            OmopVocabularyVersion::STATUS_IMPORTING,
        ];
        if (! in_array($version->getState(), [...$interruptible, OmopVocabularyVersion::STATUS_FAILED], true)) {
            $this->error("Version {$version->id} is {$version->getState()}; only an uploading, queued, importing or failed import can be resumed.");

            return self::FAILURE;
        }

        if (in_array($version->getState(), $interruptible, true)) {
            if (! $this->confirm('Only resume once the original import process has stopped. Has it?')) {
                return self::FAILURE;
            }

            $version->moveTo(OmopVocabularyVersion::STATUS_FAILED, ['error' => 'Import process stopped']);
        }

        $this->info("Resuming version {$version->id} from the ".($version->phase->value ?? 'plan').' phase.');

        try {
            $coordinator->retry($version->refresh());
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $version->refresh();
        if (in_array($version->getState(), [OmopVocabularyVersion::STATUS_QUEUED, OmopVocabularyVersion::STATUS_IMPORTING], true)) {
            $this->info("Version {$version->id} is {$version->getState()} on the vocabulary queue.");
            $this->line("   Follow it with: php artisan app:omop-vocabulary-list {$version->id} --watch");

            return self::SUCCESS;
        }

        if ($version->getState() !== OmopVocabularyVersion::STATUS_READY) {
            $this->error("Version {$version->id} is {$version->getState()}: {$version->error}");

            return self::FAILURE;
        }

        $this->info("Version {$version->id} is ready.");

        return self::SUCCESS;
    }
}
