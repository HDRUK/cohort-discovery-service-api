<?php

namespace App\Services\Vocabulary;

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

class VocabularyActivator
{
    public function __construct(
        private VocabularyDatabases $databases,
        private VocabularySchema $schema
    ) {
    }

    public function activate(int $versionId, ?int $activatedBy): bool
    {
        try {
            $swapped = $this->databases->exclusively(fn () => $this->swapIn($versionId, $activatedBy));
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

    public function ensureBaseline(): ?OmopVocabularyVersion
    {
        $active = OmopVocabularyVersion::active()->first();
        if ($active !== null) {
            return $active;
        }

        $live = $this->databases->liveDatabase();
        if ($this->databases->managedTablesIn($live) === []) {
            return null;
        }

        $schemaDifferences = $this->schema->differences($live);
        $warnings = array_values(array_filter([
            $schemaDifferences === [] ? null : ['code' => 'schema_mismatch', 'details' => $schemaDifferences],
            $this->schema->incompleteTablesWarning($live),
        ]));

        return OmopVocabularyVersion::create([
            'label' => 'Baseline',
            'source' => OmopVocabularyVersionSource::BASELINE,
            'status' => OmopVocabularyVersionStatus::ACTIVE,
            'cdm_version' => config('omop.cdm_version'),
            'database_name' => $live,
            'athena_release' => $this->schema->releaseOf($live),
            'row_counts' => $this->schema->estimatedRowCounts($live),
            'warnings' => $warnings === [] ? null : $warnings,
            'activated_at' => now(),
        ]);
    }

    private function swapIn(int $versionId, ?int $activatedBy): bool
    {
        $finishedEarlierSwap = $this->recoverInterruptedActivation();
        $target = OmopVocabularyVersion::findOrFail($versionId);

        if ($target->status === OmopVocabularyVersionStatus::ACTIVE) {
            return $finishedEarlierSwap?->id === $target->id;
        }

        if (! $target->status->canBeActivated()) {
            throw new VocabularyActivationException(
                "Version {$target->id} is {$target->status->value} and can't be activated."
            );
        }

        $outgoing = $this->ensureBaseline();
        $this->preflight($target, $outgoing);

        $previousStatus = $target->status;
        $incomingDatabase = $target->database_name;
        $outgoingDatabase = $outgoing !== null ? $this->databases->databaseNameFor($outgoing) : null;

        $target->transitionTo(OmopVocabularyVersionStatus::ACTIVATING, ['previous_status' => $previousStatus]);

        try {
            if ($outgoingDatabase !== null) {
                $this->databases->create($outgoingDatabase);
            }

            $this->databases->swap($outgoingDatabase, $incomingDatabase);
        } catch (Throwable $e) {
            $target->refresh()->transitionTo($previousStatus, ['previous_status' => null]);

            throw $e;
        }

        try {
            $this->recordSwap($target, $outgoing, $outgoingDatabase, $activatedBy);
        } catch (Throwable $e) {
            $this->undoSwap($incomingDatabase, $outgoingDatabase, $e);
            $target->refresh()->transitionTo($previousStatus, ['previous_status' => null]);

            throw $e;
        }

        return true;
    }

    private function recoverInterruptedActivation(): ?OmopVocabularyVersion
    {
        $interrupted = OmopVocabularyVersion::where('status', OmopVocabularyVersionStatus::ACTIVATING)->first();
        if ($interrupted === null) {
            return null;
        }

        $swapNeverHappened = $this->databases->managedTablesIn($interrupted->database_name) !== [];
        if ($swapNeverHappened) {
            $interrupted->transitionTo(
                $interrupted->previous_status ?? OmopVocabularyVersionStatus::READY,
                ['previous_status' => null]
            );

            return null;
        }

        $outgoing = OmopVocabularyVersion::active()->first();
        $this->recordSwap(
            $interrupted,
            $outgoing,
            $outgoing !== null ? $this->databases->databaseNameFor($outgoing) : null,
            null
        );

        return $interrupted->refresh();
    }

    private function recordSwap(
        OmopVocabularyVersion $incoming,
        ?OmopVocabularyVersion $outgoing,
        ?string $outgoingDatabase,
        ?int $activatedBy
    ): void {
        DB::transaction(function () use ($incoming, $outgoing, $outgoingDatabase, $activatedBy) {
            $outgoing?->transitionTo(OmopVocabularyVersionStatus::ARCHIVED, [
                'database_name' => $outgoingDatabase,
                'deactivated_at' => now(),
            ]);

            $incoming->transitionTo(OmopVocabularyVersionStatus::ACTIVE, [
                'database_name' => $this->databases->liveDatabase(),
                'previous_status' => null,
                'activated_by' => $activatedBy,
                'activated_at' => now(),
                'deactivated_at' => null,
                'error' => null,
            ]);
        });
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

        $missing = $this->databases->missingTablesIn($target->database_name);
        if ($missing !== []) {
            throw new VocabularyActivationException(
                "Version {$target->id} is missing tables: ".implode(', ', $missing).'.'
            );
        }

        $incomplete = $this->schema->incompleteTablesWarning($target->database_name);
        if ($incomplete !== null) {
            throw new VocabularyActivationException("Version {$target->id} can't go live: {$incomplete['message']}");
        }

        $differences = $this->schema->differences($target->database_name);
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
                $this->databases->archiveLiveInto($incomingDatabase);
            } else {
                $this->databases->swap($incomingDatabase, $outgoingDatabase);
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
