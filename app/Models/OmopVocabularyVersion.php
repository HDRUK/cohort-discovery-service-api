<?php

namespace App\Models;

use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyLoadMethod;
use App\Enums\OmopVocabularyVersionSource;
use App\Enums\OmopVocabularyVersionStatus;
use App\Exceptions\InvalidVocabularyStatusTransition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OmopVocabularyVersion extends Model
{
    protected $fillable = [
        'label',
        'source',
        'status',
        'previous_status',
        'phase',
        'cdm_version',
        'database_name',
        'source_disk',
        'source_prefix',
        'files',
        'options',
        'load_method',
        'athena_release',
        'row_counts',
        'vocabularies',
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
        'previous_status' => OmopVocabularyVersionStatus::class,
        'phase' => OmopVocabularyImportPhase::class,
        'load_method' => OmopVocabularyLoadMethod::class,
        'files' => 'array',
        'options' => 'array',
        'row_counts' => 'array',
        'vocabularies' => 'array',
        'warnings' => 'array',
        'activated_at' => 'datetime',
        'deactivated_at' => 'datetime',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', OmopVocabularyVersionStatus::ACTIVE);
    }

    public function transitionTo(OmopVocabularyVersionStatus $to, array $attributes = []): void
    {
        if (! $this->status->canTransitionTo($to)) {
            throw new InvalidVocabularyStatusTransition($this->id, $this->status, $to);
        }

        $this->update(array_merge($attributes, ['status' => $to]));
    }

    public function scopeAllowedToBecome(Builder $query, OmopVocabularyVersionStatus $to): Builder
    {
        return $query->whereIn('status', OmopVocabularyVersionStatus::allowedBefore($to));
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function activator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(OmopVocabularyImportChunk::class, 'version_id');
    }

    public function recognisedFiles(): array
    {
        return array_values(array_filter($this->files ?? [], fn (array $file) => $file['table'] !== null));
    }

    public function chunkSizeBytes(): int
    {
        return (int) ($this->options['chunk_size_bytes'] ?? config('omop.imports.chunk_size_mb') * 1024 * 1024);
    }
}
