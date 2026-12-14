<?php

namespace App\Models;

use App\Enums\TaskType;
use App\Rules\IdOrUuid;
use App\Traits\Downloadable;
use App\Traits\ResolvesByIdOrPid;
use Hdruk\LaravelSearchAndFilter\Traits\Filter;
use Hdruk\LaravelSearchAndFilter\Traits\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Enum;
use App\Enums\DistributionQueryType;
use Carbon\Carbon;

/**
 * @OA\Schema(
 *     schema="Query",
 *     type="object",
 *     title="Query",
 *     required={"pid","name","definition"},
 *
 *     @OA\Property(property="id", type="integer", example=1),
 *     @OA\Property(property="pid", type="string", example="qry_abc123"),
 *     @OA\Property(property="name", type="string", example="Cardiology cohort query"),
 *     @OA\Property(property="user_id", type="integer", nullable=true, example=2),
 *     @OA\Property(
 *         property="definition",
 *         type="array",
 *         description="Structured query definition (array of rule objects)",
 *
 *         @OA\Items(type="object")
 *     ),
 *
 *     @OA\Property(property="created_at", type="string", format="date-time", example="2025-08-06T12:34:56Z")
 * )
 *
 * @property int $id
 * @property string $pid
 * @property string|null $name
 * @property int|null $user_id
 * @property array<string, mixed> $definition
 * @property string|null $query_type
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 *
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Task> $tasks
 * @property-read \App\Models\User|null $user
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
class Query extends Model
{
    use Downloadable;
    use Filter;
    use HasFactory;
    use ResolvesByIdOrPid;
    use Search;
    use SoftDeletes;

    public $timestamps = true;

    protected $fillable = [
        'pid',
        'name',
        'user_id',
        'definition',
        'created_at',
        'updated_at',
        'deleted_at',
        'query_type',
    ];

    protected $casts = [
        'definition' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    protected static array $searchableColumns = [
        'pid',
        'name',
        'definition',
    ];

    protected static array $sortableColumns = [
        'name',
        'created_at',
    ];

    public static function downloadableFields(): array
    {
        return [
            'id',
            'pid',
            'name',
            'definition',
            'created_at',
        ];
    }

    public function getValidationRules(string $context): array
    {
        return match (strtolower($context)) {
            'index' => [
                'search_term' => 'nullable|string|max:255',
            ],
            'show' => [
                'key' => [
                    'required',
                    new IdOrUuid(),
                ],
            ],
            'store' => [
                'name' => 'nullable|string|min:3|max:255',
                'definition' => 'required|array',
                'collection_filter' => 'nullable|array',
                'task_type' => [
                    'required',
                    new Enum(TaskType::class),
                ],
            ],
            'update' => [
                'name' => 'sometimes|string|min:3|max:255',
                'definition' => 'sometimes|array',
                'task_type' => [
                    'sometimes',
                    new Enum(TaskType::class),
                ],
            ],
            'delete' => [
                'key' => [
                    'required',
                    new IdOrUuid(),
                ],
            ],
            'deletebulk' => [
                'keys' => 'required|array|min:1',
                'keys.*' => [
                    'required',
                    new IdOrUuid(),
                ],
            ],
            default => [],
        };
    }

    public static function createDistributionQuery(Collection $collection, DistributionQueryType $type, int $userId): self
    {
        $code = $type->value;
        $name = sprintf('%s-%s-%s', $collection->name, $code, Carbon::now()->format('Ymd_His'));
        $collectionId = $collection->id;

        $query = self::create([
            'user_id' => $userId,
            'pid' => (string) Str::uuid(),
            'name' => $name,
            'definition' => [
                'code' => $code,
            ],
            'query_type' => $code,
        ]);

        $query->tasks()->create([
            'pid' => (string) Str::uuid(),
            'collection_id' => $collectionId,
            'task_type' => TaskType::B,
        ]);

        $query->refresh()->load('tasks');

        return $query;
    }

    protected static function booted(): void
    {
        static::creating(function ($query) {
            $query->pid = $query->pid ?? (string) Str::uuid();
        });
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'query_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /**
     * Matches the query name or any concept name in the definition, ignoring case.
     *
     * Concept names are the readable part of a query (the web app builds its
     * "People who..." text from them), while names are often just a UUID.
     * JSON_SEARCH on the '$**.name' path looks only at "name" values at any
     * depth, so JSON keys and other values (categories, ids) never match.
     * The definition column is JSON with a binary collation, hence LOWER().
     */
    public function scopeSearchNameOrConcepts(Builder $query, ?string $term): Builder
    {
        if ($term === null || trim($term) === '') {
            return $query;
        }

        $pattern = '%' . mb_strtolower(trim($term)) . '%';

        return $query->where(function (Builder $q) use ($pattern) {
            $q->where('name', 'LIKE', $pattern)
                ->orWhereRaw(
                    "JSON_SEARCH(LOWER(definition), 'one', ?, NULL, '$**.name') IS NOT NULL",
                    [$pattern]
                );
        });
    }
}
