<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyConceptChange;
use App\Models\OmopVocabularyVersion;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class VocabularyDeltaCalculator
{
    public const FIELD_CHANGES = [
        'name_changed' => 'concept_name',
        'domain_changed' => 'domain_id',
        'class_changed' => 'concept_class_id',
        'standard_changed' => 'standard_concept',
    ];

    private const VALIDITY_CHANGES = [
        'invalidated' => 'old_invalid_reason IS NULL AND new_invalid_reason IS NOT NULL',
        'revalidated' => 'old_invalid_reason IS NOT NULL AND new_invalid_reason IS NULL',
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

        $liveDatabase = $this->manager->liveDatabase();
        $incoming = $this->manager->qualified($version->database_name, 'concept');
        $id = $version->id;

        OmopVocabularyConceptChange::where('version_id', $id)->delete();

        if ($this->liveHasConcepts()) {
            $live = $this->manager->qualified($liveDatabase, 'concept');
            $this->insertRemovals($id, $live, $incoming);
            $this->insertFieldAndValidityChanges($id, $live, $incoming);
            $this->attachReplacements($version);
        }

        $added = $this->addedConcepts($version->database_name, $liveDatabase)
            ->selectRaw('n.vocabulary_id, COUNT(*) AS total')
            ->groupBy('n.vocabulary_id')
            ->pluck('total', 'vocabulary_id')
            ->map(fn ($total) => (int) $total)
            ->all();
        $dropped = $this->droppedVocabularies($version);

        $version->update([
            'compared_to_version_id' => OmopVocabularyVersion::active()->value('id'),
            'delta_summary' => $this->summary($id, $added),
            'vocabularies' => $this->vocabularies($version, $dropped, $added),
            'warnings' => $this->warnings($version, $dropped),
        ]);

        $this->coordinator->completePhase($version, OmopVocabularyImportPhase::DELTA);
    }

    public function addedConcepts(string $database, string $comparedToDatabase): Builder
    {
        $comparedHasConcepts = in_array('concept', $this->manager->managedTablesIn($comparedToDatabase), true);

        return DB::table($database.'.concept as n')
            ->when($comparedHasConcepts, fn (Builder $query) => $query
                ->leftJoin($comparedToDatabase.'.concept as o', 'o.concept_id', '=', 'n.concept_id')
                ->whereNull('o.concept_id'));
    }

    private function liveHasConcepts(): bool
    {
        return in_array('concept', $this->manager->managedTablesIn($this->manager->liveDatabase()), true);
    }

    private function insertRemovals(int $id, string $live, string $incoming): void
    {
        DB::statement(
            'INSERT INTO '.self::CHANGES_TABLE.' '.self::COLUMNS."
             SELECT ?, o.concept_id, o.concept_name, o.vocabulary_id, o.domain_id, 'removed', NULL
             FROM {$live} o LEFT JOIN {$incoming} n ON n.concept_id = o.concept_id
             WHERE n.concept_id IS NULL",
            [$id]
        );
    }

    private function insertFieldAndValidityChanges(int $id, string $live, string $incoming): void
    {
        $fieldOf = self::FIELD_CHANGES + array_fill_keys(array_keys(self::VALIDITY_CHANGES), 'invalid_reason');
        $conditionOf = array_map(
            fn (string $field) => "NOT (CAST(old_{$field} AS BINARY) <=> CAST(new_{$field} AS BINARY))",
            self::FIELD_CHANGES
        ) + self::VALIDITY_CHANGES;

        $comparedColumns = collect($fieldOf)->unique()
            ->map(fn (string $field) => "NULLIF(o.{$field}, '') AS old_{$field}, NULLIF(n.{$field}, '') AS new_{$field}")
            ->implode(', ');
        $anyChange = collect($conditionOf)->map(fn (string $condition) => "({$condition})")->implode(' OR ');
        $changeTypes = collect($conditionOf)->keys()
            ->map(fn (string $changeType) => "SELECT '{$changeType}' AS change_type")
            ->implode(' UNION ALL ');
        $matches = collect($conditionOf)
            ->map(fn (string $condition, string $changeType) => "WHEN '{$changeType}' THEN {$condition}")
            ->implode(' ');
        $details = collect($fieldOf)
            ->map(fn (string $field, string $changeType) => "WHEN '{$changeType}' THEN JSON_OBJECT('{$field}', JSON_OBJECT('old', old_{$field}, 'new', new_{$field}))")
            ->implode(' ');

        DB::statement(
            'INSERT INTO '.self::CHANGES_TABLE.' '.self::COLUMNS."
             SELECT ?, d.concept_id, d.concept_name, d.vocabulary_id, d.domain_id, t.change_type, CASE t.change_type {$details} END
             FROM (
                 SELECT n.concept_id, n.concept_name, n.vocabulary_id, n.domain_id, {$comparedColumns}
                 FROM {$incoming} n JOIN {$live} o ON o.concept_id = n.concept_id
                 HAVING {$anyChange}
             ) d
             JOIN ({$changeTypes}) t ON CASE t.change_type {$matches} END",
            [$id]
        );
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

    private function summary(int $id, array $added): array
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
            'added' => array_sum($added),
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

    private function vocabularies(OmopVocabularyVersion $version, array $dropped, array $added): array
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
            'added' => $added[$vocabulary['vocabulary_id']] ?? 0,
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
