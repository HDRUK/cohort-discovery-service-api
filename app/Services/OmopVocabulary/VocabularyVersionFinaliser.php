<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyVersion;
use Illuminate\Support\Facades\DB;

class VocabularyVersionFinaliser
{
    public function __construct(
        private VocabularyDatabaseManager $manager,
        private VocabularyImportCoordinator $coordinator,
        private LiveVocabularyStatus $liveStatus
    ) {
    }

    public function finalise(OmopVocabularyVersion $version): void
    {
        if ($version->status !== OmopVocabularyVersionStatus::IMPORTING || $version->phase !== OmopVocabularyImportPhase::FINALISE) {
            return;
        }

        $database = $version->database_name;

        $version->update([
            'athena_release' => $this->manager->releaseOf($database) ?? $version->athena_release,
            'row_counts' => $this->manager->rowCounts($database),
            'vocabularies' => $this->vocabularies($database),
            'warnings' => $this->warnings($version),
        ]);

        $this->coordinator->completePhase($version, OmopVocabularyImportPhase::FINALISE);
    }

    private function vocabularies(string $database): array
    {
        $vocabulary = $this->manager->qualified($database, 'vocabulary');
        $concept = $this->manager->qualified($database, 'concept');

        return array_map(fn (object $row) => [
            'vocabulary_id' => $row->vocabulary_id,
            'name' => $row->vocabulary_name,
            'release' => $row->vocabulary_version,
            'concepts' => (int) $row->concepts,
        ], DB::select(
            "SELECT v.vocabulary_id, v.vocabulary_name, v.vocabulary_version, COUNT(c.concept_id) AS concepts
             FROM {$vocabulary} v LEFT JOIN {$concept} c ON c.vocabulary_id = v.vocabulary_id
             GROUP BY v.vocabulary_id, v.vocabulary_name, v.vocabulary_version
             ORDER BY v.vocabulary_id"
        ));
    }

    private function warnings(OmopVocabularyVersion $version): array
    {
        $warnings = array_values(array_filter(
            $version->warnings ?? [],
            fn (array $warning) => ! in_array($warning['code'], ['malformed_rows', 'incomplete_tables'], true)
        ));

        $incomplete = $this->liveStatus->incompleteTablesWarning($version->database_name);
        if ($incomplete !== null) {
            $warnings[] = $incomplete;
        }

        $malformed = (int) $version->chunks()->sum('malformed_rows');
        if ($malformed > 0) {
            $warnings[] = [
                'code' => 'malformed_rows',
                'message' => number_format($malformed).' malformed rows were skipped. Samples are on the Chunks tab.',
            ];
        }

        return $warnings;
    }
}
