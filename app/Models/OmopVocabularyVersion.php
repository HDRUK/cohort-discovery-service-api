<?php

namespace App\Models;

use App\Enums\OmopVocabulary\LoadMethod;
use App\Enums\OmopVocabulary\VersionSource;
use Hdruk\LaravelModelStates\Contracts\HasStateTransitions;
use Hdruk\LaravelModelStates\Models\ModelState;
use Hdruk\LaravelModelStates\Traits\HasState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class OmopVocabularyVersion extends Model implements HasStateTransitions
{
    use HasState;

    public const STATUS_UPLOADING = 'uploading';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PLANNING = 'planning';

    public const STATUS_LOADING = 'loading';

    public const STATUS_INDEXING = 'indexing';

    public const STATUS_FINALISING = 'finalising';

    public const STATUS_READY = 'ready';

    public const STATUS_ACTIVATING = 'activating';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUS_FAILED = 'failed';

    public const IMPORT_STAGES = [
        self::STATUS_PLANNING,
        self::STATUS_LOADING,
        self::STATUS_INDEXING,
        self::STATUS_FINALISING,
    ];

    protected static array $transitions = [
        self::STATUS_UPLOADING => [self::STATUS_QUEUED, self::STATUS_FAILED],
        self::STATUS_QUEUED => [...self::IMPORT_STAGES, self::STATUS_FAILED],
        self::STATUS_PLANNING => [self::STATUS_LOADING, self::STATUS_FAILED],
        self::STATUS_LOADING => [self::STATUS_INDEXING, self::STATUS_FAILED],
        self::STATUS_INDEXING => [self::STATUS_FINALISING, self::STATUS_FAILED],
        self::STATUS_FINALISING => [self::STATUS_READY, self::STATUS_FAILED],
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

    public function modelState(): MorphOne
    {
        return $this->morphOne(ModelState::class, 'stateable');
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
