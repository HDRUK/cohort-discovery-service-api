<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyVersionSource;
use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyVersion;

class BaselineVocabularyRegistrar
{
    public function __construct(
        private VocabularyDatabaseManager $manager,
        private OmopSchemaInspector $inspector
    ) {
    }

    public function ensure(): ?OmopVocabularyVersion
    {
        $active = OmopVocabularyVersion::active()->first();
        if ($active !== null) {
            return $active;
        }

        $live = $this->manager->liveDatabase();
        if ($this->manager->managedTablesIn($live) === []) {
            return null;
        }

        $schemaDifferences = $this->inspector->differences($live);

        return OmopVocabularyVersion::create([
            'label' => 'Baseline',
            'source' => OmopVocabularyVersionSource::BASELINE,
            'status' => OmopVocabularyVersionStatus::ACTIVE,
            'cdm_version' => config('omop.cdm_version'),
            'database_name' => $live,
            'athena_release' => $this->manager->releaseOf($live),
            'row_counts' => $this->manager->rowCounts($live),
            'warnings' => $schemaDifferences === []
                ? null
                : [['code' => 'schema_mismatch', 'details' => $schemaDifferences]],
            'activated_at' => now(),
        ]);
    }
}
