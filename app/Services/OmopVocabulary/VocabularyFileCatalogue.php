<?php

namespace App\Services\OmopVocabulary;

class VocabularyFileCatalogue
{
    public const COLUMNS = [
        'concept' => [
            'concept_id', 'concept_name', 'domain_id', 'vocabulary_id', 'concept_class_id',
            'standard_concept', 'concept_code', 'valid_start_date', 'valid_end_date', 'invalid_reason',
        ],
        'concept_ancestor' => [
            'ancestor_concept_id', 'descendant_concept_id', 'min_levels_of_separation', 'max_levels_of_separation',
        ],
        'concept_relationship' => [
            'concept_id_1', 'concept_id_2', 'relationship_id', 'valid_start_date', 'valid_end_date', 'invalid_reason',
        ],
        'concept_synonym' => ['concept_id', 'concept_synonym_name', 'language_concept_id'],
        'vocabulary' => [
            'vocabulary_id', 'vocabulary_name', 'vocabulary_reference', 'vocabulary_version', 'vocabulary_concept_id',
        ],
        'domain' => ['domain_id', 'domain_name', 'domain_concept_id'],
        'concept_class' => ['concept_class_id', 'concept_class_name', 'concept_class_concept_id'],
        'relationship' => [
            'relationship_id', 'relationship_name', 'is_hierarchical', 'defines_ancestry',
            'reverse_relationship_id', 'relationship_concept_id',
        ],
        'drug_strength' => [
            'drug_concept_id', 'ingredient_concept_id', 'amount_value', 'amount_unit_concept_id',
            'numerator_value', 'numerator_unit_concept_id', 'denominator_value', 'denominator_unit_concept_id',
            'box_size', 'valid_start_date', 'valid_end_date', 'invalid_reason',
        ],
    ];

    public const OPTIONAL_TABLES = ['drug_strength'];

    private const CPT4_FILE = 'concept_cpt4.csv';

    /**
     * @return list<string>
     */
    public function requiredTables(): array
    {
        return array_values(array_diff(array_keys(self::COLUMNS), self::OPTIONAL_TABLES));
    }

    /**
     * @param  list<array{name: string, size_bytes: int}>  $files
     * @return list<array{name: string, size_bytes: int, table: ?string, status: string, reason: ?string}>
     */
    public function describe(array $files): array
    {
        return array_map(function (array $file) {
            $table = $this->tableFor($file['name']);

            return [
                'name' => $file['name'],
                'size_bytes' => (int) $file['size_bytes'],
                'table' => $table,
                'status' => $table === null ? 'skipped' : 'recognised',
                'reason' => $table === null ? $this->skipReason($file['name']) : null,
            ];
        }, $files);
    }

    /**
     * @param  list<array{table: ?string}>  $describedFiles
     * @return list<string>
     */
    public function missingRequiredFiles(array $describedFiles): array
    {
        $present = array_column($describedFiles, 'table');

        return array_values(array_map(
            fn (string $table) => strtoupper($table).'.csv',
            array_diff($this->requiredTables(), $present)
        ));
    }

    /**
     * @param  list<array{name: string, table: ?string}>  $describedFiles
     * @return list<string>
     */
    public function duplicateTables(array $describedFiles): array
    {
        $tables = array_filter(array_column($describedFiles, 'table'));

        return array_values(array_unique(array_diff_assoc($tables, array_unique($tables))));
    }

    /**
     * @param  list<array{name: string, table: ?string}>  $describedFiles
     * @return list<array{code: string, message: string}>
     */
    public function skippedFileWarnings(array $describedFiles): array
    {
        $warnings = [];
        foreach ($describedFiles as $file) {
            if ($file['table'] === null && strtolower($file['name']) === self::CPT4_FILE) {
                $warnings[] = [
                    'code' => 'cpt4_skipped',
                    'message' => "{$file['name']} was skipped (CPT4 isn't imported).",
                ];
            }
        }

        return $warnings;
    }

    public function headerProblem(string $fileName, string $table, string $headerLine): ?string
    {
        $headerLine = rtrim($headerLine, "\r\n");

        if (str_starts_with($headerLine, '"')) {
            return "{$fileName} has every line wrapped in quotes. Load the file exactly as Athena ships it.";
        }

        $found = array_map('strtolower', explode("\t", $headerLine));
        if ($found !== self::COLUMNS[$table]) {
            return "{$fileName} has the wrong columns. Expected ".implode(', ', self::COLUMNS[$table])
                .', found '.implode(', ', $found).'.';
        }

        return null;
    }

    public function tableFor(string $fileName): ?string
    {
        if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'csv') {
            return null;
        }

        $table = strtolower(pathinfo($fileName, PATHINFO_FILENAME));

        return array_key_exists($table, self::COLUMNS) ? $table : null;
    }

    private function skipReason(string $fileName): string
    {
        if (strtolower($fileName) === self::CPT4_FILE) {
            return 'cpt4_not_imported';
        }

        return strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) === 'csv' ? 'not_a_vocabulary_table' : 'not_a_csv';
    }
}
