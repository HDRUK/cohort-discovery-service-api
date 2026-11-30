<?php

namespace App\Models;

use App\Enums\OmopVocabularyVersionSource;
use App\Enums\OmopVocabularyVersionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OmopVocabularyVersion extends Model
{
    protected $fillable = [
        'label',
        'source',
        'status',
        'cdm_version',
        'database_name',
        'athena_release',
        'row_counts',
        'warnings',
        'error',
        'created_by',
        'activated_by',
        'activated_at',
        'deactivated_at',
    ];

    protected $casts = [
        'source' => OmopVocabularyVersionSource::class,
        'status' => OmopVocabularyVersionStatus::class,
        'row_counts' => 'array',
        'warnings' => 'array',
        'activated_at' => 'datetime',
        'deactivated_at' => 'datetime',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', OmopVocabularyVersionStatus::ACTIVE);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function activator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }
}
