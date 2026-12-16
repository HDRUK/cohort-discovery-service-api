<?php

namespace App\Services\Submitters;

use App\Enums\MissingDataTable;
use App\Models\Collection;
use App\Models\Query;
use App\Models\Task;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use App\Services\Collections\CollectionBacklogLimiter;
use App\Services\Features\FeatureResolver;
use App\Support\QueryDefinitionInspector;
use Carbon\Carbon;
use DB;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

class QuerySubmissionService
{
    private $tag = 'QuerySubmissionService';

    public function __construct(
        protected Query $queryModel,
        protected Collection $collectionModel,
        protected Task $taskModel,
        protected TaskFailureRecorder $taskFailureRecorder,
        protected QueryDefinitionInspector $inspector,
        protected CollectionBacklogLimiter $backlogLimiter,
        protected ActivityLogger $activityLogger,
        protected FeatureResolver $featureResolver,
    ) {
    }

    public function handle(array $data, int $userId): array
    {
        $user = User::findOrFail($userId);

        if (! $this->allCollectionsVisibleTo($user, $data['collection_filter'] ?? [])) {
            $exception = new AuthorizationException('One or more collections are not available to this user.');

            $this->activityLogger->failed('queries', null, $exception, [
                'user_id' => $user->id,
                'requested_collection_pids' => $data['collection_filter'],
            ]);

            throw $exception;
        }

        // Wrapped in a transaction to ensure nothing is orphaned on failure
        // which could prevent the system from functioning properly when
        // this many moving parts are in play (Queries/Tasks/Observers and Jobs).
        //
        try {
            return DB::transaction(function () use ($data, $userId, $user) {
                // Generate the query
                $query = Query::create([
                    'pid' => Str::uuid(),
                    'name' => $data['name'],
                    'definition' => $data['definition'],
                    'user_id' => $userId,
                ]);

                if (is_null($data['name'])) {
                    $query->update(['name' => $query->pid]);
                }

                // Get relevant collections
                $collections = Collection::query()
                    ->visibleToUser($user)
                    ->when(! empty($data['collection_filter']), function ($q) use ($data) {
                        $q->whereIn('pid', $data['collection_filter']);
                    })
                    ->select(['id', 'pid', 'name', 'type', 'location_enabled', 'death_enabled', 'specimen_enabled'])
                    ->get();

                $pendingCounts = $this->backlogLimiter->pendingCountsFor($collections->pluck('id'));

                // Determine, once, whether this query targets the location/death
                // tables, and whether each is enabled for this user via feature flag.
                $categories = $this->inspector->categoriesUsed($data['definition']);
                $usesLocation = in_array(MissingDataTable::Location->value, $categories, true)
                    || $this->inspector->usesDemographicLocation($data['definition']);
                $usesDeath = in_array(MissingDataTable::Death->value, $categories, true)
                    || $this->inspector->usesDemographicDeath($data['definition']);
                $usesSpecimen = in_array(MissingDataTable::Specimen->value, $categories, true);
                $locationFeatureOn = $this->featureResolver->active('query-builder-use-location', $user);
                $deathFeatureOn = $this->featureResolver->active('query-builder-use-death', $user);

                // Create tasks
                $tasks = $collections->map(function ($collection) use (
                    $query,
                    $data,
                    $usesLocation,
                    $usesDeath,
                    $usesSpecimen,
                    $locationFeatureOn,
                    $deathFeatureOn,
                    $pendingCounts
                ) {
                    $task = Task::create([
                        'pid' => Str::uuid(),
                        'query_id' => $query->id,
                        'collection_id' => $collection->id,
                        'created_at' => Carbon::now(),
                        'task_type' => $data['task_type'],
                    ]);

                    // Block the task for this collection when it queries a table
                    // that is disabled for this user (feature off) or missing for this
                    // collection (flag off) - failing it with a clear reason.
                    $pendingCount = $pendingCounts[$collection->id] ?? 0;

                    if ($this->backlogLimiter->isSaturated($pendingCount)) {
                        $this->recordBacklogBlock($collection, $query, $pendingCount);
                        $this->taskFailureRecorder->failWithReasons(
                            $task,
                            [CollectionBacklogLimiter::BLOCKED_REASON],
                            CollectionBacklogLimiter::ERROR_CLASS
                        );

                        return $task;
                    }

                    $reasons = [];
                    if ($usesLocation && (! $locationFeatureOn || ! $collection->location_enabled)) {
                        $reasons[] = MissingDataTable::Location->reason();
                    }
                    if ($usesDeath && (! $deathFeatureOn || ! $collection->death_enabled)) {
                        $reasons[] = MissingDataTable::Death->reason();
                    }
                    if ($usesSpecimen && ! $collection->specimen_enabled) {
                        $reasons[] = MissingDataTable::Specimen->reason();
                    }
                    if (! empty($reasons)) {
                        $this->taskFailureRecorder->failWithReasons($task, $reasons);
                    }

                    // Offload side effects (job dispatching) to observers - TODO
                    return $task;
                });

                return [
                    'query_pid' => $query->pid,
                    'task_count' => $tasks->count(),
                    'task_pids' => $tasks->pluck('pid'),
                ];
            });
        } catch (\Throwable $e) {
            \Log::error($this->tag.' - failed: '.$e->getMessage());

            return [
                'query_pid' => null,
                'task_count' => null,
                'task_pids' => null,
            ];
        }
    }

    private function allCollectionsVisibleTo(User $user, array $collectionPids): bool
    {
        if (empty($collectionPids)) {
            return true;
        }

        return ! Collection::query()
            ->whereIn('pid', $collectionPids)
            ->whereNotIn('collections.id', Collection::query()->visibleToUser($user)->select('collections.id'))
            ->exists();
    }

    private function recordBacklogBlock(Collection $collection, Query $query, int $pendingCount): void
    {
        \Log::warning($this->tag.' - collection backlog exceeded', [
            'collection_pid' => $collection->pid,
            'collection_name' => $collection->name,
            'pending_tasks' => $pendingCount,
            'limit' => $this->backlogLimiter->limit(),
            'query_pid' => $query->pid,
        ]);

        $this->activityLogger->custom('collections', 'task_backlog_blocked', $collection, [
            'pending_tasks' => $pendingCount,
            'limit' => $this->backlogLimiter->limit(),
            'query_pid' => $query->pid,
        ]);
    }
}
