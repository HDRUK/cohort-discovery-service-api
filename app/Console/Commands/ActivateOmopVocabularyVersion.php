<?php

namespace App\Console\Commands;

use App\Enums\OmopVocabularyVersionStatus;
use App\Exceptions\VocabularyActivationException;
use App\Jobs\ActivateVocabularyVersion;
use App\Models\OmopVocabularyVersion;
use Illuminate\Console\Command;

class ActivateOmopVocabularyVersion extends Command
{
    protected $signature = 'app:omop-vocabulary-activate
                            {version : The ID of the vocabulary version to make live (an archived version rolls back to it)}
                            {--sync : Run the activation in this process instead of queueing it}
                            {--confirm-impact : Confirm you have reviewed high-impact changes to concepts used in live data}';

    protected $description = 'Make an OMOP vocabulary version live by atomically swapping it in, archiving the current one.';

    public function handle(): int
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

        if (! $version->status->canBeActivated()) {
            $this->error("Version {$version->id} is {$version->status->value} and can't be activated.");

            return self::FAILURE;
        }

        if (($version->impact_summary['requires_impact_confirmation'] ?? false) && ! $this->option('confirm-impact')) {
            $this->error("Version {$version->id} changes concepts used in live data. Review its impact, then re-run with --confirm-impact.");

            return self::FAILURE;
        }

        if (! $this->option('sync')) {
            ActivateVocabularyVersion::dispatch($version->id);
            $this->info("Queued activation of version {$version->id}. Follow it with app:omop-vocabulary-list.");

            return self::SUCCESS;
        }

        try {
            ActivateVocabularyVersion::dispatchSync($version->id);
        } catch (VocabularyActivationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Version {$version->id} is now live.");

        return self::SUCCESS;
    }
}
