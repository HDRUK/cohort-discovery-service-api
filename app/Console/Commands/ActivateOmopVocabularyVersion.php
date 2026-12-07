<?php

namespace App\Console\Commands;

use App\Enums\OmopVocabularyVersionStatus;
use App\Exceptions\VocabularyActivationException;
use App\Models\OmopVocabularyVersion;
use App\Services\Vocabulary\VocabularyActivator;
use Illuminate\Console\Command;

class ActivateOmopVocabularyVersion extends Command
{
    protected $signature = 'app:omop-vocabulary-activate
                            {version : The ID of the vocabulary version to make live (an archived version rolls back to it)}';

    protected $description = 'Make an OMOP vocabulary version live by atomically swapping it in, archiving the current one.';

    public function handle(VocabularyActivator $activator): int
    {
        $version = OmopVocabularyVersion::find($this->argument('version'));

        if ($version === null) {
            $this->error("Vocabulary version [{$this->argument('version')}] not found.");

            return self::FAILURE;
        }

        if ($version->status === OmopVocabularyVersionStatus::ACTIVE) {
            $this->error("Version {$version->id} is already active.");

            return self::FAILURE;
        }

        $interrupted = $version->status === OmopVocabularyVersionStatus::ACTIVATING;
        if (! $interrupted && ! $version->status->canBeActivated()) {
            $this->error("Version {$version->id} is {$version->status->value} and can't be activated.");

            return self::FAILURE;
        }

        if ($interrupted) {
            $this->warn("Version {$version->id} was left activating by an interrupted run. Finishing or undoing that swap first.");
        }

        try {
            $activator->activate($version->id, null);
        } catch (VocabularyActivationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Version {$version->id} is now live.");

        return self::SUCCESS;
    }
}
