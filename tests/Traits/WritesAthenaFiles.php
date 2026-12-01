<?php

namespace Tests\Traits;

use App\Enums\OmopVocabularyImportMode;
use App\Enums\OmopVocabularyVersionSource;
use App\Models\OmopVocabularyVersion;
use App\Services\OmopVocabulary\VocabularyFileCatalogue;
use App\Services\OmopVocabulary\VocabularyImportCoordinator;
use App\Services\OmopVocabulary\VocabularyImportStarter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

trait WritesAthenaFiles
{
    protected string $importDisk = 'vocabulary-imports-test';

    protected function fakeImportDisk(): void
    {
        Storage::fake($this->importDisk);
        config(['omop.imports.disk' => $this->importDisk]);
    }

    protected function athenaRows(): array
    {
        return [
            'VOCABULARY.csv' => [
                ['None', 'OMOP Standardized Vocabularies', 'OMOP generated', 'v5.0 27-FEB-26', '44819096'],
                ['TestVocab', 'Test vocabulary', 'Example reference', 'TestVocab 2026-02-01', '9900000'],
            ],
            'DOMAIN.csv' => [
                ['Condition', 'Condition', '19'],
                ['Observation', 'Observation', '27'],
            ],
            'CONCEPT_CLASS.csv' => [
                ['Clinical Finding', 'Clinical Finding', '9900010'],
            ],
            'RELATIONSHIP.csv' => [
                ['Is a', 'Is a', '1', '1', 'Subsumes', '9900011'],
                ['Subsumes', 'Subsumes', '1', '0', 'Is a', '9900012'],
            ],
            'CONCEPT.csv' => [
                ['9900101', 'Example finding', 'Condition', 'TestVocab', 'Clinical Finding', 'S', 'EX101', '20200101', '20991231', ''],
                ['9900102', 'Finding with "quoted" text', 'Condition', 'TestVocab', 'Clinical Finding', 'S', 'EX102', '20200101', '20991231', ''],
                ['9900103', 'Deprecated finding', 'Condition', 'TestVocab', 'Clinical Finding', '', 'EX103', '20200101', '20250101', 'D'],
                ['9900104', 'Child finding', 'Condition', 'TestVocab', 'Clinical Finding', 'S', 'EX104', '20200101', '20991231', ''],
                ['9900105', 'Observation finding', 'Observation', 'TestVocab', 'Clinical Finding', 'S', 'EX105', '20200101', '20991231', ''],
            ],
            'CONCEPT_RELATIONSHIP.csv' => [
                ['9900104', '9900101', 'Is a', '20200101', '20991231', ''],
                ['9900101', '9900104', 'Subsumes', '20200101', '20991231', ''],
            ],
            'CONCEPT_SYNONYM.csv' => [
                ['9900101', 'Example finding synonym', '4180186'],
                ['9900102', 'Another "quoted" synonym', '4180186'],
            ],
            'CONCEPT_ANCESTOR.csv' => [
                ['9900101', '9900101', '0', '0'],
                ['9900101', '9900104', '1', '1'],
                ['9900104', '9900104', '0', '0'],
            ],
            'DRUG_STRENGTH.csv' => [
                ['9900201', '9900202', '', '8576', '', '', '', '', '', '20260105', '20991231', ''],
            ],
        ];
    }

    protected function athenaFiles(?array $rows = null): array
    {
        $files = [];
        foreach ($rows ?? $this->athenaRows() as $name => $fileRows) {
            $table = strtolower(pathinfo($name, PATHINFO_FILENAME));
            $lines = [implode("\t", VocabularyFileCatalogue::COLUMNS[$table])];
            foreach ($fileRows as $row) {
                $lines[] = implode("\t", $row);
            }
            $files[$name] = implode("\n", $lines)."\n";
        }

        return $files;
    }

    protected function putImportFiles(array $files): string
    {
        $prefix = 'vocabulary-imports/test-'.Str::lower(Str::random(8));
        foreach ($files as $name => $contents) {
            Storage::disk($this->importDisk)->put("{$prefix}/{$name}", $contents);
        }

        return $prefix;
    }

    protected function createImport(
        array $files,
        OmopVocabularyImportMode $mode = OmopVocabularyImportMode::FRESH,
        ?OmopVocabularyVersion $base = null,
        ?int $chunkSizeBytes = null
    ): OmopVocabularyVersion {
        $prefix = $this->putImportFiles($files);

        $version = app(VocabularyImportStarter::class)->create(
            'Test import',
            $mode,
            $base?->id,
            null,
            array_map(fn (string $name) => ['name' => $name, 'size_bytes' => strlen($files[$name])], array_keys($files)),
            OmopVocabularyVersionSource::CLI,
            $this->importDisk,
            $prefix,
            null
        );

        if ($chunkSizeBytes !== null) {
            $version->update(['options' => array_merge($version->options, ['chunk_size_bytes' => $chunkSizeBytes])]);
        }

        return $version;
    }

    protected function import(
        array $files,
        OmopVocabularyImportMode $mode = OmopVocabularyImportMode::FRESH,
        ?OmopVocabularyVersion $base = null,
        ?int $chunkSizeBytes = null
    ): OmopVocabularyVersion {
        $version = $this->createImport($files, $mode, $base, $chunkSizeBytes);

        app(VocabularyImportCoordinator::class)->queue($version);

        return $version->refresh();
    }
}
