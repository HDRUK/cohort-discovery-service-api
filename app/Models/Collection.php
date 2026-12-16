<?php

namespace App\Models;

use App\Contracts\ValidatableModel;
use App\Enums\DistributionQueryType;
use App\Enums\MissingDataTable;
use App\Enums\TaskType;
use App\Rules\SupportedByBunnyVersion;
use App\Services\QueryContext\QueryContextType;
use App\Traits\ResolvesByIdOrPid;
use Hdruk\LaravelModelStates\Contracts\HasStateTransitions;
use Hdruk\LaravelModelStates\Models\ModelState;
use Hdruk\LaravelModelStates\Models\State;
use Hdruk\LaravelModelStates\Traits\HasState;
use Hdruk\LaravelSearchAndFilter\Traits\Filter;
use Hdruk\LaravelSearchAndFilter\Traits\Search;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * @OA\Schema(
 *     schema="Collection",
 *     type="object",
 *     title="Collection",
 *     description="A data collection (cohort) containing tasks, distributions and host relationship metadata.",
 *     required={"name","pid","type"},
 *
 *     @OA\Property(property="id", type="integer", example=1),
 *     @OA\Property(property="name", type="string", example="Cardiology Cohort"),
 *     @OA\Property(property="pid", type="string", example="col_abc123"),
 *     @OA\Property(property="url", type="string", format="uri", example="https://example.org/collections/col_abc123"),
 *     @OA\Property(property="type", type="string", description="Query context type (enum)", example="FHIR"),
 *     @OA\Property(property="custodian_id", type="integer", nullable=true, example=2),
 *     @OA\Property(property="created_at", type="string", format="date-time", example="2025-08-06T12:34:56Z"),
 *     @OA\Property(property="updated_at", type="string", format="date-time", example="2025-08-06T12:34:56Z"),
 *     @OA\Property(
 *         property="tasks",
 *         type="array",
 *         description="Tasks associated with this collection",
 *
 *         @OA\Items(ref="#/components/schemas/Task")
 *     ),
 *
 *     @OA\Property(
 *         property="host",
 *         ref="#/components/schemas/CollectionHost",
 *         nullable=true,
 *         description="Associated collection host"
 *     ),
 *
 *     @OA\Property(
 *         property="workgroups",
 *         type="array",
 *         description="Associated workgroups",
 *
 *         @OA\Items(ref="#/components/schemas/Workgroup")
 *     )
 * )
 *
 * @property int $id
 * @property string $name
 * @property string $pid
 * @property QueryContextType $type
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read ModelState|null $modelState
 * @property-read State|null $state
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Task> $tasks
 * @property-read \App\Models\ResultFile|null $latestMetadataResultFile
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Distribution> $demographics
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Distribution> $concepts
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Distribution> $conceptCountsByCategory
 * @property-read \App\Models\RegressionTestHasCollection $regressionTestPivot
 */
class Collection extends Model implements HasStateTransitions, ValidatableModel
{
    use Filter;
    use HasFactory;
    use HasState;
    use ResolvesByIdOrPid;
    use Search;
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_SUSPENDED = 'suspended';
    public const FILTER_DELETED = 'deleted';

    public $table = 'collections';

    public $timestamps = true;

    protected $fillable = [
        'name',
        'description',
        'url',
        'pid',
        'type',
        'custodian_id',
        'status',
        'updated_at',
        'workgroup_ids',
        'is_synthetic',
        'location_enabled',
        'death_enabled',
        'specimen_enabled',
    ];

    protected $casts = [
        'type' => QueryContextType::class,
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'last_active' => 'datetime',
        'deleted_at' => 'datetime',
        'is_synthetic' => 'boolean',
        'location_enabled' => 'boolean',
        'death_enabled' => 'boolean',
        'specimen_enabled' => 'boolean',
    ];

    protected static array $searchableColumns = [
        'name',
        'url',
        'pid',
    ];

    protected static array $sortableColumns = [
        'name',
    ];

    protected static array $filterableColumns = [
        'created_at',
        'updated_at',
        'status',
        'type',
    ];

    protected static array $groupableColumns = [
        'custodian',
    ];

    protected $appends = ['last_ping'];
    //needed to eager load for last_ping that is always appended
    protected $with = ['lastAActivity', 'lastBActivity'];

    protected static array $transitions = [
        self::STATUS_DRAFT => [
            self::STATUS_PENDING,
            self::STATUS_ACTIVE,
            self::STATUS_REJECTED,
            self::STATUS_SUSPENDED,
        ],
        self::STATUS_PENDING => [
            self::STATUS_DRAFT,
            self::STATUS_ACTIVE,
            self::STATUS_REJECTED,
            self::STATUS_SUSPENDED,
        ],
        self::STATUS_ACTIVE => [
            self::STATUS_DRAFT,
            self::STATUS_SUSPENDED,
        ],
        self::STATUS_REJECTED => [
            self::STATUS_DRAFT,
            self::STATUS_ACTIVE,
        ],
        self::STATUS_SUSPENDED => [
            self::STATUS_DRAFT,
            self::STATUS_ACTIVE,
        ],
    ];

    public function getValidationRules(string $context): array
    {
        return match (strtolower($context)) {
            'index' => [],
            'show' => [
                'id' => 'required|integer|exists:collections,id',
            ],
            'store' => [
                'name' => 'required|string|min:3|max:255',
                'description' => 'sometimes|string|min:0|max:65535',
                'url' => 'required|string|max:255',
                'pid' => 'required|string',
                'type' => 'required|string',
                'custodian_id' => 'required|integer|exists:custodians,id',
                'status' => 'required|boolean',
                'is_synthetic' => 'sometimes|boolean',
                'location_enabled' => 'sometimes|boolean',
                'death_enabled' => 'sometimes|boolean',
                'specimen_enabled' => 'sometimes|boolean',
            ],
            'update' => [
                'id' => 'required|integer|exists:collections,id',
                'name' => 'sometimes|string|min:3|max:255',
                'description' => 'sometimes|string|min:0|max:65535',
                'url' => 'sometimes|string|max:255',
                'pid' => 'sometimes|string',
                'type' => 'sometimes|string',
                'custodian_id' => 'sometimes|integer|exists:custodians,id',
                'status' => 'sometimes|boolean',
                'state' => 'sometimes|string',
                'host_id' => ['sometimes', 'integer', Rule::exists('collection_hosts', 'id')->whereNull('deleted_at')],
                'is_synthetic' => 'sometimes|boolean',
                'location_enabled' => ['sometimes', 'boolean', new SupportedByBunnyVersion(MissingDataTable::Location)],
                'death_enabled' => ['sometimes', 'boolean', new SupportedByBunnyVersion(MissingDataTable::Death)],
                'specimen_enabled' => ['sometimes', 'boolean', new SupportedByBunnyVersion(MissingDataTable::Specimen)],
            ],
            'destroy' => [
                'id' => 'required|integer|exists:collections,id',
            ],
            'addtoworkgroup' => [
                'workgroup_id' => 'required|integer|exists:workgroups,id',
            ],
            'removefromworkgroup' => [],
            default => [],
        };
    }

    public static function getStateTransitions(): array
    {
        return static::$transitions;
    }

    public function modelState(): MorphOne
    {
        return $this->morphOne(ModelState::class, 'stateable');
    }

    /** @return BelongsTo<Custodian, $this> */
    public function custodian(): BelongsTo
    {
        return $this->belongsTo(Custodian::class);
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function latestDemographicTask(): HasOne
    {
        return $this->hasOne(Task::class)->ofMany(
            ['created_at' => 'max', 'id' => 'max'],
            function (Builder $q) {
                $q->where('task_type', TaskType::B)
                    ->whereRelation('submittedQuery', 'query_type', DistributionQueryType::DEMOGRAPHICS->value);
            }
        );
    }

    public function latestConceptTask(): HasOne
    {
        return $this->hasOne(Task::class)->ofMany(
            ['created_at' => 'max', 'id' => 'max'],
            function (Builder $q) {
                $q->where('task_type', TaskType::B)
                    ->whereRelation('submittedQuery', 'query_type', DistributionQueryType::GENERIC->value);
            }
        );
    }

    public function latestSuccessfulDemographicTask(): HasOne
    {
        return $this->hasOne(Task::class)->ofMany(
            ['created_at' => 'max', 'id' => 'max'],
            function (Builder $q) {
                $q->where('task_type', TaskType::B)
                    ->whereRelation('submittedQuery', 'query_type', DistributionQueryType::DEMOGRAPHICS->value)
                    ->whereHas('result');
            }
        );
    }

    public function latestSuccessfulConceptTask(): HasOne
    {
        return $this->hasOne(Task::class)->ofMany(
            ['created_at' => 'max', 'id' => 'max'],
            function (Builder $q) {
                $q->where('task_type', TaskType::B)
                    ->whereRelation('submittedQuery', 'query_type', DistributionQueryType::GENERIC->value)
                    ->whereHas('result');
            }
        );
    }

    public function latestSuccessfulDemographicResultFile(): HasOne
    {
        return $this->hasOne(ResultFile::class)->ofMany(
            ['updated_at' => 'max', 'id' => 'max'],
            function (Builder $q) {
                $q->where('file_name', 'demographics.distribution')
                    ->where('status', 'done');
            }
        );
    }

    /**
     * @return HasOne<ResultFile, $this>
     */
    public function latestSuccessfulConceptResultFile(): HasOne
    {
        return $this->hasOne(ResultFile::class)->ofMany(
            ['updated_at' => 'max', 'id' => 'max'],
            function (Builder $q) {
                $q->where('file_name', 'code.distribution')
                    ->where('status', 'done');
            }
        );
    }

    /**
     * The latest query a BUNNY actually answered. The API also gives a result to tasks it refuses itself
     * (e.g. the collection has no Specimen data) without sending them to any BUNNY, so tasks with a run
     * from the 'system' worker are excluded.
     */
    public function lastSuccessfulQuery(): HasOne
    {
        return $this->hasOne(Task::class)->ofMany(
            ['created_at' => 'max', 'id' => 'max'],
            function (Builder $q) {
                $q->where('task_type', TaskType::A)
                  ->whereDoesntHave('runs', fn (Builder $r) => $r->where('worker_id', TaskRun::SYSTEM_WORKER_ID))
                  ->whereHas('result');
            }
        );
    }

    /**
     * The latest query a BUNNY actually ran, failed or not (collection health warns if it failed). Tasks
     * the API refuses itself (e.g. no Specimen data) are marked failed without any BUNNY seeing them, so
     * tasks with a run from the 'system' worker are excluded.
     */
    public function lastQuery(): HasOne
    {
        return $this->hasOne(Task::class)->ofMany(
            ['created_at' => 'max', 'id' => 'max'],
            function (Builder $q) {
                $q->where('task_type', TaskType::A)
                  ->whereDoesntHave('runs', fn (Builder $r) => $r->where('worker_id', TaskRun::SYSTEM_WORKER_ID))
                  ->whereNotNull('completed_at');
            }
        );
    }

    public function resultFiles(): HasMany
    {
        return $this->hasMany(ResultFile::class);
    }

    public function demographics(): HasMany
    {
        $latest = Distribution::query()
            ->selectRaw('MAX(id) as id')
            ->where('category', 'DEMOGRAPHICS')
            ->groupBy('collection_id', 'concept_id');

        return $this->hasMany(Distribution::class, 'collection_id')
            ->joinSub($latest, 'latest', function ($join) {
                $join->on('distributions.id', '=', 'latest.id');
            })
            ->select('distributions.*');
    }

    public function concepts(): HasMany
    {
        $latest = DB::table('distributions')
            ->selectRaw('collection_id, concept_id, MAX(id) as id')
            ->where('concept_id', '>', 0)
            ->groupBy('collection_id', 'concept_id');

        return $this->hasMany(Distribution::class, 'collection_id')
            ->joinSub($latest, 'latest', function ($join) {
                $join->on('distributions.id', '=', 'latest.id');
            })
            ->select('distributions.*');
    }

    public function conceptCountsByCategory(): HasMany
    {
        $latest = DB::table('distributions')
            ->selectRaw('collection_id, category, concept_id, MAX(id) as id')
            ->where('concept_id', '>', 0)
            ->groupBy('collection_id', 'category', 'concept_id');

        return $this->hasMany(Distribution::class, 'collection_id')
            ->joinSub($latest, 'latest', function ($join) {
                $join->on('distributions.id', '=', 'latest.id');
            })
            ->selectRaw('distributions.collection_id, distributions.category, COUNT(*) as nconcepts')
            ->groupBy('distributions.collection_id', 'distributions.category');
    }

    public function latestDemographic(): HasOne
    {
        return $this->hasOne(Distribution::class)->ofMany(
            ['created_at' => 'max', 'id' => 'max'],
            function (Builder $q) {
                $q->where('category', 'DEMOGRAPHICS')
                    ->where('name', 'SEX');
            }
        );
    }

    public function latestConcept(): HasOne
    {
        return $this->hasOne(Distribution::class)->ofMany(
            ['created_at' => 'max', 'id' => 'max'],
            function (Builder $q) {
                $q->where('concept_id', '>', 0);
            }
        );
    }

    public function host(): HasOneThrough
    {
        return $this->hasOneThrough(
            CollectionHost::class,
            CollectionHostHasCollection::class,
            'collection_id',
            'id',
            'id',
            'collection_host_id'
        );
    }

    public function config(): HasOne
    {
        return $this->hasOne(CollectionConfig::class);
    }

    public function workgroups(): BelongsToMany
    {
        return $this->belongsToMany(
            Workgroup::class,
            'workgroup_has_collection',
            'collection_id',
            'workgroup_id',
        );
    }

    public function metadata(): HasMany
    {
        return $this->hasMany(CollectionMetadata::class);
    }

    /** @return HasOne<CollectionMetadata, $this> */
    public function latestMetadata(): HasOne
    {
        return $this->hasOne(CollectionMetadata::class)->latestOfMany();
    }

    public function latestMetadataResultFile(): HasOne
    {
        return $this->hasOne(ResultFile::class, 'collection_id')
            ->ofMany(
                [
                    'updated_at' => 'max',
                    'id' => 'max',
                ],
                fn ($query) => $query->where('file_name', 'like', '%metadata.bcos')
            );
    }

    public function scopeVisibleToUser(Builder $query, User $user): void
    {
        if ($user->roles()->where('name', 'admin')->exists()) {
            return;
        }

        $userWorkgroupIds = $user->workgroups()->select('workgroups.id');
        $userCustodianIds = $user->custodians()->select('custodians.id');

        $query->where(
            fn ($q) => $q
                ->where(
                    fn ($qq) => $qq
                        ->whereHas('workgroups', fn ($wq) => $wq->whereIn('workgroups.id', $userWorkgroupIds))
                        ->whereRelation('modelState.state', 'states.slug', self::STATUS_ACTIVE)
                )
                ->orWhereIn('custodian_id', $userCustodianIds)
        );
    }

    public function scopeWithTaskCounts(Builder $query): Builder
    {
        return $query->withCount([
            'tasks as n_a_tasks' => fn ($q) =>
                $q->whereNotNull('completed_at')->where('task_type', TaskType::A),

            'tasks as n_b_tasks' => fn ($q) =>
                $q->whereNotNull('completed_at')->where('task_type', TaskType::B),
        ]);
    }

    public function lastAActivity(): HasOne
    {
        return $this->hasOne(CollectionActivityLog::class, 'collection_id')
            ->ofMany(
                ['updated_at' => 'max', 'id' => 'max'],
                fn ($q) => $q->where('task_type', TaskType::A->value)
            );
    }

    public function lastBActivity(): HasOne
    {
        return $this->hasOne(CollectionActivityLog::class, 'collection_id')
            ->ofMany(
                ['updated_at' => 'max', 'id' => 'max'],
                fn ($q) => $q->where('task_type', TaskType::B->value)
            );
    }

    public function getLastPingAttribute(): array
    {

        $a = $this->relationLoaded('lastAActivity')
            ? $this->lastAActivity
            : $this->lastAActivity()->first();

        $b = $this->relationLoaded('lastBActivity')
            ? $this->lastBActivity
            : $this->lastBActivity()->first();

        return [
            'a' => $a,
            'b' => $b,
        ];
    }
}
