<?php

namespace App\Console\Commands;

use App\Exceptions\VocabularyActivationException;
use App\Exceptions\VocabularyRefreshException;
use App\Models\OmopVocabularyVersion;
use App\Services\Vocabulary\VersionActivator;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;

class ActivateOmopVocabularyVersion extends Command
{
    protected $signature = 'app:omop-vocabulary-activate
                            {version : The ID of the vocabulary version to make live (an archived version rolls back to it)}
                            {--refresh : Only re-run the distribution view and concept ancestor refreshes for the live version}';

    protected $description = 'Make an OMOP vocabulary version live by atomically swapping it in, archiving the current one.';

    public function handle(VersionActivator $activator): int
    {
        $version = OmopVocabularyVersion::find($this->argument('version'));

        if ($version === null) {
            $this->error("Vocabulary version [{$this->argument('version')}] not found.");

            return self::FAILURE;
        }

        if ($version->getState() === OmopVocabularyVersion::STATUS_ACTIVE) {
            if ($this->option('refresh')) {
                return $this->refresh($activator, $version);
            }

            $this->error("Version {$version->id} is already active. Use --refresh to re-run its refreshes.");

            return self::FAILURE;
        }

        if ($this->option('refresh')) {
            $this->error("Version {$version->id} isn't live, so --refresh can't run for it. Nothing was swapped.");

            return self::FAILURE;
        }

        $interrupted = $version->getState() === OmopVocabularyVersion::STATUS_ACTIVATING;
        if (! $interrupted && ! $version->canTransitionTo(OmopVocabularyVersion::STATUS_ACTIVATING)) {
            $this->error("Version {$version->id} is {$version->getState()} and can't be activated.");

            return self::FAILURE;
        }

        if ($interrupted) {
            $this->warn("Version {$version->id} was left activating by an interrupted run. Finishing or undoing that swap first.");
        }

        try {
            $swapped = $activator->activate($version->id, null);
        } catch (VocabularyActivationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (VocabularyRefreshException $e) {
            $this->reportFailedRefresh($version, $e);

            return self::FAILURE;
        } catch (LockTimeoutException) {
            $this->error('Another vocabulary import or activation is running (lock omop-vocabulary). Nothing was swapped; try again when it has finished.');

            return self::FAILURE;
        }

        $this->info($swapped ? "Version {$version->id} is now live." : "Version {$version->id} was already live; nothing changed.");

        return self::SUCCESS;
    }

    private function refresh(VersionActivator $activator, OmopVocabularyVersion $version): int
    {
        try {
            $activator->refreshDependants();
        } catch (VocabularyRefreshException $e) {
            $this->reportFailedRefresh($version, $e);

            return self::FAILURE;
        }

        $this->info("Refreshed the distribution views and concept ancestors for version {$version->id}.");

        return self::SUCCESS;
    }

    private function reportFailedRefresh(OmopVocabularyVersion $version, VocabularyRefreshException $e): void
    {
        $this->warn("Version {$version->id} is live, but refreshing the distribution views failed: {$e->getMessage()}");
        $this->line("   Retry the refresh with: php artisan app:omop-vocabulary-activate {$version->id} --refresh");
    }
}
