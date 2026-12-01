<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyVersionSource;
use App\Enums\OmopVocabularyVersionStatus;
use App\Exceptions\VocabularyActivationException;
use App\Jobs\PopulateLocalConceptAncestors;
use App\Jobs\RefreshDistributionConceptsView;
use App\Jobs\RefreshLatestDistributionsView;
use App\Models\OmopVocabularyVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class VocabularyVersionActivator
{
    public function __construct(
        private VocabularyDatabaseManager $manager,
        private OmopSchemaInspector $inspector,
        private BaselineVocabularyRegistrar $registrar,
        private VocabularyLock $lock
    ) {
    }

    public function activate(int $versionId, ?int $activatedBy): bool
    {
        try {
            $swapped = $this->lock->run(fn () => $this->swapIn($versionId, $activatedBy));
        } catch (VocabularyActivationException $e) {
            OmopVocabularyVersion::whereKey($versionId)->update(['error' => $e->getMessage()]);

            throw $e;
        }

        if (! $swapped) {
            return false;
        }

        RefreshLatestDistributionsView::dispatchSync();
        RefreshDistributionConceptsView::dispatchSync();
        PopulateLocalConceptAncestors::dispatchSync();

        return true;
    }

    private function swapIn(int $versionId, ?int $activatedBy): bool
    {
        $target = OmopVocabularyVersion::findOrFail($versionId);

        if ($target->status === OmopVocabularyVersionStatus::ACTIVE) {
            return false;
        }

        if (! $target->status->canBeActivated()) {
            throw new VocabularyActivationException(
                "Version {$target->id} is {$target->status->value} and can't be activated."
            );
        }

        if (OmopVocabularyVersion::appendIsCopying()) {
            throw new VocabularyActivationException(
                'An append import is copying its base version. Activate once it has finished copying.'
            );
        }

        $outgoing = $this->registrar->ensure();
        $this->preflight($target, $outgoing);

        $previousStatus = $target->status;
        $incomingDatabase = $target->database_name;
        $outgoingDatabase = $outgoing !== null ? $this->manager->databaseNameFor($outgoing) : null;

        $target->update(['status' => OmopVocabularyVersionStatus::ACTIVATING]);

        try {
            if ($outgoingDatabase !== null) {
                $this->manager->create($outgoingDatabase);
            }

            $this->manager->swap($outgoingDatabase, $incomingDatabase);
        } catch (Throwable $e) {
            $target->update(['status' => $previousStatus]);

            throw $e;
        }

        try {
            DB::transaction(function () use ($target, $outgoing, $outgoingDatabase, $activatedBy) {
                $outgoing?->update([
                    'status' => OmopVocabularyVersionStatus::ARCHIVED,
                    'database_name' => $outgoingDatabase,
                    'deactivated_at' => now(),
                ]);

                $target->update([
                    'status' => OmopVocabularyVersionStatus::ACTIVE,
                    'database_name' => $this->manager->liveDatabase(),
                    'activated_by' => $activatedBy,
                    'activated_at' => now(),
                    'deactivated_at' => null,
                    'error' => null,
                ]);
            });
        } catch (Throwable $e) {
            $this->undoSwap($incomingDatabase, $outgoingDatabase, $e);
            $target->update(['status' => $previousStatus]);

            throw $e;
        }

        return true;
    }

    private function preflight(OmopVocabularyVersion $target, ?OmopVocabularyVersion $outgoing): void
    {
        if ($outgoing !== null && $outgoing->cdm_version !== $target->cdm_version) {
            throw new VocabularyActivationException(
                "Version {$target->id} uses OMOP CDM {$target->cdm_version}, but the live vocabulary uses CDM {$outgoing->cdm_version}."
            );
        }

        if ($target->database_name === null) {
            throw new VocabularyActivationException("Version {$target->id} has no database to activate.");
        }

        if ($target->source === OmopVocabularyVersionSource::BASELINE) {
            return;
        }

        $missing = $this->manager->missingTablesIn($target->database_name);
        if ($missing !== []) {
            throw new VocabularyActivationException(
                "Version {$target->id} is missing tables: ".implode(', ', $missing).'.'
            );
        }

        $differences = $this->inspector->differences($target->database_name);
        if ($differences !== []) {
            throw new VocabularyActivationException(
                "Version {$target->id} doesn't match the expected schema: ".implode('; ', $differences).'.'
            );
        }
    }

    private function undoSwap(string $incomingDatabase, ?string $outgoingDatabase, Throwable $cause): void
    {
        try {
            if ($outgoingDatabase === null) {
                $this->manager->archiveLiveInto($incomingDatabase);
            } else {
                $this->manager->swap($incomingDatabase, $outgoingDatabase);
            }
        } catch (Throwable $e) {
            Log::critical('Vocabulary swap could not be undone after a failed status update', [
                'incoming_database' => $incomingDatabase,
                'outgoing_database' => $outgoingDatabase,
                'cause' => $cause->getMessage(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
