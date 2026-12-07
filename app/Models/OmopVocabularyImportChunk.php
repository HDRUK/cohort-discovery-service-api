<?php

namespace App\Models;

use App\Enums\OmopVocabulary\ChunkStatus;
use App\Enums\OmopVocabulary\ImportPhase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OmopVocabularyImportChunk extends Model
{
    protected $fillable = [
        'version_id',
        'phase',
        'table_name',
        'file',
        'range_start',
        'range_end',
        'status',
        'rows_loaded',
        'malformed_rows',
        'malformed_samples',
        'attempts',
        'error',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'phase' => ImportPhase::class,
        'status' => ChunkStatus::class,
        'malformed_samples' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function version(): BelongsTo
    {
        return $this->belongsTo(OmopVocabularyVersion::class, 'version_id');
    }
}
