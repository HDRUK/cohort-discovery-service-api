<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyVersion;

class LiveVocabularyStatus
{
    public const EMPTY = 'empty';

    public const PARTIAL = 'partial';

    public const COMPLETE = 'complete';

    public function __construct(
        private VocabularyDatabaseManager $manager,
        private VocabularyFileCatalogue $catalogue
    ) {
    }

    public function describe(): array
    {
        $live = $this->manager->liveDatabase();
        $incomplete = $this->manager->incompleteTablesIn($live, $this->catalogue->requiredTables());
        $state = $this->state($incomplete);
        $active = OmopVocabularyVersion::active()->first();

        return [
            'state' => $state,
            'message' => $this->message($state, $incomplete),
            'missing_tables' => $incomplete['missing'],
            'empty_tables' => $incomplete['empty'],
            'athena_release' => $this->manager->releaseOf($live),
            'active_version' => $active === null ? null : [
                'id' => $active->id,
                'label' => $active->label,
                'athena_release' => $active->athena_release,
                'row_counts' => $active->row_counts,
            ],
            'import_in_progress' => OmopVocabularyVersion::whereIn('status', [
                OmopVocabularyVersionStatus::UPLOADING,
                OmopVocabularyVersionStatus::QUEUED,
                OmopVocabularyVersionStatus::IMPORTING,
                OmopVocabularyVersionStatus::ACTIVATING,
            ])->exists(),
            'can_append' => $state !== self::EMPTY,
        ];
    }

    public function incompleteTablesWarning(string $database): ?array
    {
        $incomplete = $this->manager->incompleteTablesIn($database, $this->catalogue->requiredTables());
        if ($incomplete['missing'] === [] && $incomplete['empty'] === []) {
            return null;
        }

        return [
            'code' => 'incomplete_tables',
            'message' => 'Required vocabulary tables are '.implode(' and ', array_filter([
                $incomplete['missing'] === [] ? null : 'missing ('.implode(', ', $incomplete['missing']).')',
                $incomplete['empty'] === [] ? null : 'empty ('.implode(', ', $incomplete['empty']).')',
            ])).'.',
            'missing_tables' => $incomplete['missing'],
            'empty_tables' => $incomplete['empty'],
        ];
    }

    public function isEmpty(): bool
    {
        $incomplete = $this->manager->incompleteTablesIn($this->manager->liveDatabase(), ['concept']);

        return $incomplete['missing'] !== [] || $incomplete['empty'] !== [];
    }

    private function state(array $incomplete): string
    {
        if (in_array('concept', $incomplete['missing'], true) || in_array('concept', $incomplete['empty'], true)) {
            return self::EMPTY;
        }

        return $incomplete['missing'] === [] && $incomplete['empty'] === [] ? self::COMPLETE : self::PARTIAL;
    }

    private function message(string $state, array $incomplete): string
    {
        return match ($state) {
            self::EMPTY => 'No vocabulary is loaded. Import a full Athena release (fresh) and activate it.',
            self::PARTIAL => 'The live vocabulary is incomplete ('
                .implode('; ', array_filter([
                    $incomplete['missing'] === [] ? null : 'missing: '.implode(', ', $incomplete['missing']),
                    $incomplete['empty'] === [] ? null : 'empty: '.implode(', ', $incomplete['empty']),
                ]))
                .'). Import a full Athena release (fresh) and activate it.',
            default => 'The live vocabulary has every required table.',
        };
    }
}
