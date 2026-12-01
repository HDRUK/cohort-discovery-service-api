<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyConceptChange;
use App\Models\OmopVocabularyVersion;
use Illuminate\Support\Facades\DB;

class VocabularyDeltaCalculator
{
    public const FIELD_CHANGES = [
        'name_changed' => 'concept_name',
        'domain_changed' => 'domain_id',
        'class_changed' => 'concept_class_id',
        'standard_changed' => 'standard_concept',
    ];

    private const CHANGES_TABLE = 'omop_vocabulary_concept_changes';

    private const COLUMNS = '(version_id, concept_id, concept_name, vocabulary_id, domain_id, change_type, changes)';

    public function __construct(
        private VocabularyDatabaseManager $manager,
        private VocabularyImportCoordinator $coordinator
    ) {
    }

    public function calculate(OmopVocabularyVersion $version): void
    {
        if ($version->status !== OmopVocabularyVersionStatus::IMPORTING || $version->phase !== OmopVocabularyImportPhase::DELTA) {
            return;
        }

        $live = $this->manager->qualified($this->manager->liveDatabase(), 'concept');
        $incoming = $this->manager->qualified($version->database_name, 'concept');
        $id = $version->id;

        OmopVocabularyConceptChange::where('version_id', $id)->delete();

        if ($this->liveHasConcepts()) {
            $this->insertPresenceChanges($id, $live, $incoming);
            $this->insertFieldChanges($id, $live, $incoming);
            $this->insertValidityChanges($id, $live, $incoming);
            $this->attachReplacements($version);
        } else {
            $this->insertEverythingAsAdded($id, $incoming);
        }

        $dropped = $this->droppedVocabularies($version);

        $version->update([
            'compared_to_version_id' => OmopVocabularyVersion::active()->value('id'),
            'delta_summary' => $this->summary($id),
            'vocabularies' => $this->vocabularies($version, $dropped),
            'warnings' => $this->warnings($version, $dropped),
        ]);

        $this->coordinator->completePhase($version, OmopVocabularyImportPhase::DELTA);
    }

    private function liveHasConcepts(): bool
    {
        return in_array('concept', $this->manager->managedTablesIn($this->manager->liveDatabase()), true);
    }

    private function insertEverythingAsAdded(int $id, string $incoming): void
    {
        DB::statement(
            'INSERT INTO '.self::CHANGES_TABLE.' '.self::COLUMNS."
             SELECT ?, n.concept_id, n.concept_name, n.vocabulary_id, n.domain_id, 'added', NULL
             FROM {$incoming} n",
            [$id]
        );
    }

    private function insertPresenceChanges(int $id, string $live, string $incoming): void
    {
        DB::statement(
            'INSERT INTO '.self::CHANGES_TABLE.' '.self::COLUMNS."
             SELECT ?, n.concept_id, n.concept_name, n.vocabulary_id, n.domain_id, 'added', NULL
             FROM {$incoming} n LEFT JOIN {$live} o ON o.concept_id = n.concept_id
             WHERE o.concept_id IS NULL",
            [$id]
        );

        DB::statement(
            'INSERT INTO '.self::CHANGES_TABLE.' '.self::COLUMNS."
             SELECT ?, o.concept_id, o.concept_name, o.vocabulary_id, o.domain_id, 'removed', NULL
             FROM {$live} o LEFT JOIN {$incoming} n ON n.concept_id = o.concept_id
             WHERE n.concept_id IS NULL",
            [$id]
        );
    }

    private function insertFieldChanges(int $id, string $live, string $incoming): void
    {
        foreach (self::FIELD_CHANGES as $changeType => $field) {
            $old = "NULLIF(o.{$field}, '')";
            $new = "NULLIF(n.{$field}, '')";

            DB::statement(
                'INSERT INTO '.self::CHANGES_TABLE.' '.self::COLUMNS."
                 SELECT ?, n.concept_id, n.concept_name, n.vocabulary_id, n.domain_id, ?,
                        JSON_OBJECT(?, JSON_OBJECT('old', {$old}, 'new', {$new}))
                 FROM {$incoming} n JOIN {$live} o ON o.concept_id = n.concept_id
                 WHERE NOT (CAST({$old} AS BINARY) <=> CAST({$new} AS BINARY))",
                [$id, $changeType, $field]
            );
        }
    }

    private function insertValidityChanges(int $id, string $live, string $incoming): void
    {
        $old = "NULLIF(o.invalid_reason, '')";
        $new = "NULLIF(n.invalid_reason, '')";

        foreach (['invalidated' => "{$old} IS NULL AND {$new} IS NOT NULL", 'revalidated' => "{$old} IS NOT NULL AND {$new} IS NULL"] as $changeType => $condition) {
            DB::statement(
                'INSERT INTO '.self::CHANGES_TABLE.' '.self::COLUMNS."
                 SELECT ?, n.concept_id, n.concept_name, n.vocabulary_id, n.domain_id, ?,
                        JSON_OBJECT('invalid_reason', JSON_OBJECT('old', {$old}, 'new', {$new}))
                 FROM {$incoming} n JOIN {$live} o ON o.concept_id = n.concept_id
                 WHERE {$condition}",
                [$id, $changeType]
            );
        }
    }

    private function attachReplacements(OmopVocabularyVersion $version): void
    {
        $relationships = $this->manager->qualified($version->database_name, 'concept_relationship');

        foreach (['Concept replaced by', 'Maps to'] as $relationship) {
            DB::statement(
                'UPDATE '.self::CHANGES_TABLE." c
                 JOIN {$relationships} r ON r.concept_id_1 = c.concept_id
                 SET c.replacement_concept_id = r.concept_id_2, c.replacement_relationship_id = r.relationship_id
                 WHERE c.version_id = ? AND c.change_type = 'invalidated' AND c.replacement_concept_id IS NULL
                   AND r.relationship_id = ? AND r.concept_id_2 <> r.concept_id_1 AND NULLIF(r.invalid_reason, '') IS NULL",
                [$version->id, $relationship]
            );
        }
    }

    private function summary(int $id): array
    {
        $byType = OmopVocabularyConceptChange::where('version_id', $id)
            ->selectRaw('change_type, COUNT(*) AS total')
            ->groupBy('change_type')
            ->pluck('total', 'change_type')
            ->map(fn ($total) => (int) $total);

        $changed = OmopVocabularyConceptChange::where('version_id', $id)
            ->whereNotIn('change_type', ['added', 'removed'])
            ->distinct()
            ->count('concept_id');

        return [
            'added' => $byType->get('added', 0),
            'removed' => $byType->get('removed', 0),
            'changed' => $changed,
            'by_type' => $byType->except(['added', 'removed'])->all(),
        ];
    }

    private function droppedVocabularies(OmopVocabularyVersion $version): array
    {
        $incomingIds = array_column($version->vocabularies ?? [], 'concepts', 'vocabulary_id');

        return collect($this->liveConceptCounts())
            ->filter(fn (int $concepts, string $vocabularyId) => $concepts > 0 && ($incomingIds[$vocabularyId] ?? 0) === 0)
            ->all();
    }

    private function vocabularies(OmopVocabularyVersion $version, array $dropped): array
    {
        $live = $this->manager->liveDatabase();
        $oldReleases = in_array('vocabulary', $this->manager->managedTablesIn($live), true)
            ? DB::table($live.'.vocabulary')->pluck('vocabulary_version', 'vocabulary_id')
            : collect();
        $changeCounts = OmopVocabularyConceptChange::where('version_id', $version->id)
            ->selectRaw('vocabulary_id, change_type, COUNT(DISTINCT concept_id) AS total')
            ->groupBy('vocabulary_id', 'change_type')
            ->get()
            ->groupBy('vocabulary_id');

        $countFor = function (string $vocabularyId, array $types) use ($changeCounts): int {
            return (int) ($changeCounts->get($vocabularyId)?->whereIn('change_type', $types)->sum('total') ?? 0);
        };
        $changedTypes = array_merge(array_keys(self::FIELD_CHANGES), ['invalidated', 'revalidated']);

        $rows = array_map(fn (array $vocabulary) => [
            'vocabulary_id' => $vocabulary['vocabulary_id'],
            'name' => $vocabulary['name'],
            'old_release' => $oldReleases->get($vocabulary['vocabulary_id']),
            'new_release' => $vocabulary['release'],
            'concepts' => $vocabulary['concepts'],
            'added' => $countFor($vocabulary['vocabulary_id'], ['added']),
            'removed' => $countFor($vocabulary['vocabulary_id'], ['removed']),
            'changed' => $countFor($vocabulary['vocabulary_id'], $changedTypes),
            'dropped' => false,
        ], array_values(array_filter($version->vocabularies ?? [], fn (array $vocabulary) => array_key_exists('release', $vocabulary))));

        foreach ($dropped as $vocabularyId => $concepts) {
            $rows[] = [
                'vocabulary_id' => $vocabularyId,
                'name' => null,
                'old_release' => $oldReleases->get($vocabularyId),
                'new_release' => null,
                'concepts' => 0,
                'added' => 0,
                'removed' => $concepts,
                'changed' => 0,
                'dropped' => true,
            ];
        }

        return $rows;
    }

    private function warnings(OmopVocabularyVersion $version, array $dropped): array
    {
        $warnings = array_values(array_filter(
            $version->warnings ?? [],
            fn (array $warning) => $warning['code'] !== 'vocabulary_dropped'
        ));

        foreach ($dropped as $vocabularyId => $concepts) {
            $warnings[] = [
                'code' => 'vocabulary_dropped',
                'message' => "{$vocabularyId} is not in this export (".number_format($concepts).' concepts in the live vocabulary).',
                'vocabulary_id' => $vocabularyId,
                'concepts' => $concepts,
            ];
        }

        return $warnings;
    }

    private function liveConceptCounts(): array
    {
        if (! $this->liveHasConcepts()) {
            return [];
        }

        return DB::table($this->manager->liveDatabase().'.concept')
            ->selectRaw('vocabulary_id, COUNT(*) AS total')
            ->groupBy('vocabulary_id')
            ->pluck('total', 'vocabulary_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }
}
