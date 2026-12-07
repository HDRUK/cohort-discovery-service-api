<?php

namespace App\Services\Vocabulary;

use Google\Cloud\Storage\StorageObject;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\GoogleCloudStorage\GoogleCloudStorageAdapter;

class AthenaFiles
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

    public const REQUIRED_TABLES = ['concept', 'concept_ancestor'];

    private const CPT4_FILE = 'concept_cpt4.csv';

    private ?string $disk = null;

    public static function tables(): array
    {
        return array_keys(self::COLUMNS);
    }

    public function forDisk(string $disk): static
    {
        $files = clone $this;
        $files->disk = $disk;

        return $files;
    }

    public function diskName(): string
    {
        return $this->disk ?? config('omop.imports.disk');
    }

    public function newPrefix(): string
    {
        return trim(config('omop.imports.path_prefix'), '/').'/'.Str::uuid();
    }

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

    public function missingRequiredFiles(array $describedFiles): array
    {
        $present = array_column($describedFiles, 'table');

        return array_values(array_map(
            fn (string $table) => strtoupper($table).'.csv',
            array_diff(self::REQUIRED_TABLES, $present)
        ));
    }

    public function duplicateTables(array $describedFiles): array
    {
        $tables = array_filter(array_column($describedFiles, 'table'));

        return array_values(array_unique(array_diff_assoc($tables, array_unique($tables))));
    }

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

    public function size(string $path): ?int
    {
        $filesystem = $this->filesystem();

        return $filesystem->exists($path) ? $filesystem->size($path) : null;
    }

    public function read(string $path, int $offset, int $length): string
    {
        if ($length <= 0) {
            return '';
        }

        if ($this->filesystem() instanceof GoogleCloudStorageAdapter) {
            return $this->gcsObject($path)->downloadAsString([
                'restOptions' => ['headers' => ['Range' => 'bytes='.$offset.'-'.($offset + $length - 1)]],
            ]);
        }

        $stream = $this->filesystem()->readStream($path);
        if ($stream === null) {
            throw new RuntimeException("Vocabulary file [{$path}] can't be read.");
        }

        try {
            fseek($stream, $offset);

            return (string) stream_get_contents($stream, $length);
        } finally {
            fclose($stream);
        }
    }

    public function putFile(string $path, string $localPath): void
    {
        $stream = fopen($localPath, 'r');

        try {
            if ($this->filesystem()->writeStream($path, $stream) === false) {
                throw new RuntimeException("Vocabulary file [{$path}] can't be written.");
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function skipReason(string $fileName): string
    {
        if (strtolower($fileName) === self::CPT4_FILE) {
            return 'cpt4_not_imported';
        }

        return strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) === 'csv' ? 'not_a_vocabulary_table' : 'not_a_csv';
    }

    private function filesystem(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    private function gcsObject(string $path): StorageObject
    {
        $filesystem = $this->filesystem();
        if (! $filesystem instanceof GoogleCloudStorageAdapter) {
            throw new RuntimeException("Disk [{$this->diskName()}] isn't Google Cloud Storage.");
        }

        $config = $filesystem->getConfig();
        $objectName = ltrim(trim($config['path_prefix'] ?? '', '/').'/'.$path, '/');

        return $filesystem->getClient()->bucket($config['bucket'])->object($objectName);
    }
}
