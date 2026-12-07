<?php

namespace App\Models;

use App\Enums\OmopVocabulary\ImportPhase;
use App\Enums\OmopVocabulary\LoadMethod;
use App\Enums\OmopVocabulary\VersionSource;
use App\Exceptions\InvalidVocabularyStatusTransition;
use Closure;
use Hdruk\LaravelModelStates\Contracts\HasStateTransitions;
use Hdruk\LaravelModelStates\Models\ModelState;
use Hdruk\LaravelModelStates\Traits\HasState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OmopVocabularyVersion extends Model implements HasStateTransitions
{
    use HasState;

    public const STATUS_UPLOADING = 'uploading';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_IMPORTING = 'importing';

    public const STATUS_READY = 'ready';

    public const STATUS_ACTIVATING = 'activating';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_UPLOADING,
        self::STATUS_QUEUED,
        self::STATUS_IMPORTING,
        self::STATUS_READY,
        self::STATUS_ACTIVATING,
        self::STATUS_ACTIVE,
        self::STATUS_ARCHIVED,
        self::STATUS_FAILED,
    ];

    protected static array $transitions = [
        self::STATUS_UPLOADING => [self::STATUS_QUEUED, self::STATUS_FAILED],
        self::STATUS_QUEUED => [self::STATUS_IMPORTING, self::STATUS_FAILED],
        self::STATUS_IMPORTING => [self::STATUS_READY, self::STATUS_FAILED],
        self::STATUS_READY => [self::STATUS_ACTIVATING],
        self::STATUS_ACTIVATING => [self::STATUS_ACTIVE, self::STATUS_READY, self::STATUS_ARCHIVED],
        self::STATUS_ACTIVE => [self::STATUS_ARCHIVED],
        self::STATUS_ARCHIVED => [self::STATUS_ACTIVATING],
        self::STATUS_FAILED => [self::STATUS_QUEUED],
    ];

    protected $with = ['modelState.state'];

    protected $fillable = [
        'label',
        'source',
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
        'source' => VersionSource::class,
        'phase' => ImportPhase::class,
        'load_method' => LoadMethod::class,
        'files' => 'array',
        'options' => 'array',
        'row_counts' => 'array',
        'vocabularies' => 'array',
        'warnings' => 'array',
        'activated_at' => 'datetime',
        'deactivated_at' => 'datetime',
    ];

    public static function getStateTransitions(): array
    {
        return static::$transitions;
    }

    public static function createInStatus(string $status, array $attributes): self
    {
        return DB::transaction(function () use ($status, $attributes) {
            $version = static::create($attributes);
            $version->setState($status);

            return $version;
        });
    }

    public function modelState(): MorphOne
    {
        return $this->morphOne(ModelState::class, 'stateable');
    }

    public function scopeInStatus(Builder $query, string ...$statuses): Builder
    {
        return $query->whereHas('modelState.state', fn (Builder $state) => $state->whereIn('slug', $statuses));
    }

    public function scopeActive(Builder $query): Builder
    {
        return $this->scopeInStatus($query, self::STATUS_ACTIVE);
    }

    public function canTransitionTo(string $to): bool
    {
        return in_array($to, static::$transitions[$this->getState()] ?? [], true);
    }

    public function canBeActivated(): bool
    {
        return $this->canTransitionTo(self::STATUS_ACTIVATING);
    }

    public function moveTo(string $to, array $attributes = []): void
    {
        if (! $this->moveToIfAllowed($to, $attributes)) {
            throw new InvalidVocabularyStatusTransition($this->id, $this->getState(), $to);
        }
    }

    public function moveToIfAllowed(string $to, array $attributes = [], ?Closure $condition = null): bool
    {
        $from = $this->whileLocked(function (self $locked) use ($to, $attributes, $condition) {
            if (! $locked->canTransitionTo($to) || ($condition !== null && ! $condition($locked))) {
                return null;
            }

            $from = $locked->getState();
            $locked->fill($attributes)->save();
            $locked->setState($to);

            return $from;
        });

        $this->refresh();

        if ($from === null) {
            return false;
        }

        Log::info('OMOP vocabulary version status changed', [
            'version_id' => $this->id,
            'from' => $from,
            'to' => $to,
            'phase' => $this->phase?->value,
        ]);

        return true;
    }

    public function whileLocked(Closure $callback): mixed
    {
        return DB::transaction(fn () => $callback(static::lockForUpdate()->findOrFail($this->id)));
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
