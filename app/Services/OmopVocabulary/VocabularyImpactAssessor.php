<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyConceptImpact;
use App\Models\OmopVocabularyVersion;
use Illuminate\Support\Facades\DB;

class VocabularyImpactAssessor
{
    public const IMPACTS = [
        'missing' => ['change_type' => 'removed', 'severity' => 'high', 'condition' => null],
        'invalidated' => ['change_type' => 'invalidated', 'severity' => 'medium', 'condition' => null],
        'non_standard' => [
            'change_type' => 'standard_changed',
            'severity' => 'medium',
            'condition' => "JSON_UNQUOTE(JSON_EXTRACT(c.changes, '$.standard_concept.old')) = 'S'",
        ],
        'domain_changed' => ['change_type' => 'domain_changed', 'severity' => 'medium', 'condition' => null],
        'name_changed' => ['change_type' => 'name_changed', 'severity' => 'low', 'condition' => null],
    ];

    private const DATA_TABLE = 'latest_distributions_materialised';

    private const CONCEPT_SET_TABLE = 'concept_set_has_concept';

    public function __construct(
        private VocabularyDatabaseManager $manager,
        private VocabularyImportCoordinator $coordinator
    ) {
    }

    public function assess(OmopVocabularyVersion $version): void
    {
        if ($version->status !== OmopVocabularyVersionStatus::IMPORTING || $version->phase !== OmopVocabularyImportPhase::IMPACT) {
            return;
        }

        OmopVocabularyConceptImpact::where('version_id', $version->id)->delete();

        foreach (self::IMPACTS as $impactType => $impact) {
            $this->insertImpacts($version->id, $impactType, $impact);
        }

        $warnings = $this->annotateDroppedVocabularies($version->warnings ?? []);

        $version->update([
            'warnings' => $warnings,
            'impact_summary' => $this->summary($version->id, $warnings),
        ]);

        $this->coordinator->completePhase($version, OmopVocabularyImportPhase::IMPACT);
    }

    private function insertImpacts(int $versionId, string $impactType, array $impact): void
    {
        $data = self::DATA_TABLE;
        $conceptSets = self::CONCEPT_SET_TABLE;
        $condition = $impact['condition'] === null ? '' : "AND {$impact['condition']}";

        DB::statement(
            "INSERT INTO omop_vocabulary_concept_impacts
                (version_id, concept_id, concept_name, impact_type, severity, detail, collection_ids, ncollections, in_concept_sets)
             SELECT c.version_id, c.concept_id, c.concept_name, ?, ?, c.changes,
                    (SELECT CONCAT('[', GROUP_CONCAT(DISTINCT m.collection_id ORDER BY m.collection_id), ']')
                       FROM {$data} m WHERE m.concept_id = c.concept_id),
                    (SELECT COUNT(DISTINCT m.collection_id) FROM {$data} m WHERE m.concept_id = c.concept_id),
                    (SELECT COUNT(*) FROM {$conceptSets} s WHERE s.concept_id = c.concept_id)
             FROM omop_vocabulary_concept_changes c
             WHERE c.version_id = ? AND c.change_type = ? {$condition}
               AND (c.concept_id IN (SELECT concept_id FROM {$data})
                    OR c.concept_id IN (SELECT concept_id FROM {$conceptSets}))",
            [$impactType, $impact['severity'], $versionId, $impact['change_type']]
        );
    }

    private function annotateDroppedVocabularies(array $warnings): array
    {
        $liveConcept = $this->manager->qualified($this->manager->liveDatabase(), 'concept');

        return array_map(function (array $warning) use ($liveConcept) {
            if ($warning['code'] !== 'vocabulary_dropped') {
                return $warning;
            }

            $collections = (int) DB::selectOne(
                'SELECT COUNT(DISTINCT m.collection_id) AS total FROM '.self::DATA_TABLE." m
                 JOIN {$liveConcept} c ON c.concept_id = m.concept_id
                 WHERE c.vocabulary_id = ?",
                [$warning['vocabulary_id']]
            )->total;

            $warning['used_in_data'] = $collections > 0;
            $warning['ncollections'] = $collections;
            if ($collections > 0) {
                $warning['message'] = rtrim($warning['message'], '.')."; used in {$collections} collections.";
            }

            return $warning;
        }, $warnings);
    }

    private function summary(int $versionId, array $warnings): array
    {
        $bySeverity = OmopVocabularyConceptImpact::where('version_id', $versionId)
            ->selectRaw('severity, COUNT(*) AS total')
            ->groupBy('severity')
            ->pluck('total', 'severity')
            ->map(fn ($total) => (int) $total);

        $droppedVocabularyInUse = collect($warnings)
            ->contains(fn (array $warning) => $warning['code'] === 'vocabulary_dropped' && ($warning['used_in_data'] ?? false));

        $incompleteTables = collect($warnings)->contains(fn (array $warning) => $warning['code'] === 'incomplete_tables');

        return [
            'high' => $bySeverity->get('high', 0),
            'medium' => $bySeverity->get('medium', 0),
            'low' => $bySeverity->get('low', 0),
            'requires_impact_confirmation' => $bySeverity->get('high', 0) > 0 || $droppedVocabularyInUse || $incompleteTables,
        ];
    }
}
