<?php

namespace App\Services\OmopVocabulary;

use App\Enums\OmopVocabularyImportChunkStatus;
use App\Models\OmopVocabularyImportChunk;
use Illuminate\Database\Connection;

class VocabularyChunkLedger
{
    private const TABLE = 'omop_vocabulary_import_chunks';

    public function claim(Connection $connection, OmopVocabularyImportChunk $chunk): bool
    {
        $status = $connection->table(self::TABLE)->where('id', $chunk->id)->lockForUpdate()->value('status');

        return $status !== null && $status !== OmopVocabularyImportChunkStatus::DONE->value;
    }

    public function complete(
        Connection $connection,
        OmopVocabularyImportChunk $chunk,
        int $rowsLoaded,
        int $malformedRows = 0,
        array $malformedSamples = []
    ): void {
        $connection->table(self::TABLE)->where('id', $chunk->id)->update([
            'status' => OmopVocabularyImportChunkStatus::DONE->value,
            'rows_loaded' => $rowsLoaded,
            'malformed_rows' => $malformedRows,
            'malformed_samples' => json_encode($malformedSamples),
            'error' => null,
            'finished_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
