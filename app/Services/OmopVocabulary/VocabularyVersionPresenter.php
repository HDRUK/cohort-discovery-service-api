<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyVersion;
use Illuminate\Database\Eloquent\Model;

class VocabularyVersionPresenter
{
    public function present(OmopVocabularyVersion $version): array
    {
        return [
            'id' => $version->id,
            'label' => $version->label,
            'status' => $version->status->value,
            'mode' => null,
            'source' => $version->source->value,
            'is_active' => $version->status === OmopVocabularyVersionStatus::ACTIVE,
            'cdm_version' => $version->cdm_version,
            'athena_release' => $version->athena_release,
            'database_name' => $version->database_name,
            'base_version' => null,
            'rerun_of_version_id' => null,
            'options' => null,
            'load_method' => null,
            'files' => null,
            'row_counts' => $version->row_counts,
            'delta_summary' => null,
            'impact_summary' => null,
            'warnings' => $version->warnings ?? [],
            'error' => $version->error,
            'created_by' => $this->person($version->creator),
            'activated_by' => $this->person($version->activator),
            'created_at' => $version->created_at?->toIso8601String(),
            'activated_at' => $version->activated_at?->toIso8601String(),
            'deactivated_at' => $version->deactivated_at?->toIso8601String(),
        ];
    }

    public function progress(OmopVocabularyVersion $version): array
    {
        return [
            'status' => $version->status->value,
            'phase' => $version->status === OmopVocabularyVersionStatus::ACTIVATING ? 'activating' : null,
            'percent' => null,
            'bytes_done' => null,
            'bytes_total' => null,
            'files' => [],
            'error' => $version->error,
        ];
    }

    private function person(?Model $person): ?array
    {
        return $person === null ? null : ['id' => $person->getKey(), 'name' => $person->getAttribute('name')];
    }
}
