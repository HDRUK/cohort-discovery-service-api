<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TaskType;
use App\Http\Controllers\Controller;
use App\Http\Requests\ModelBackedRequest;
use App\Models\Query;
use App\Services\Activity\ActivityLogger;
use App\Services\QueryContext\QueryContextManager;
use App\Services\QueryContext\QueryContextType;
use App\Services\Submitters\QueryRateLimiter;
use App\Services\Submitters\QuerySubmissionService;
use App\Traits\HelperFunctions;
use App\Traits\Responses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Pennant\Feature;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @OA\Tag(
 *     name="Queries",
 *     description="Endpoints for managing saved queries and query downloads"
 * )
 */
class QueryController extends Controller
{
    use HelperFunctions;
    use Responses;
    use AuthorizesRequests;

    /**
     * @OA\Get(
     *     path="/api/v1/queries",
     *     summary="List queries for the authenticated user",
     *     tags={"Queries"},
     *
     *     @OA\Parameter(
     *         name="page",
     *         in="query",
     *         description="Page number",
     *         required=false,
     *
     *         @OA\Schema(type="integer", example=1)
     *     ),
     *
     *     @OA\Parameter(
     *         name="per_page",
     *         in="query",
     *         description="Results per page",
     *         required=false,
     *
     *         @OA\Schema(type="integer", example=25)
     *     ),
     *
     *     @OA\Parameter(
     *         name="search_term",
     *         in="query",
     *         description="Case-insensitive match on the query name or any concept name in its definition",
     *         required=false,
     *
     *         @OA\Schema(type="string", maxLength=255, example="type 2 diabetes")
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Paginated list of queries",
     *
     *         @OA\JsonContent(
     *             type="object",
     *
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Query")),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     )
     * )
     */
    public function index(ModelBackedRequest $request, ActivityLogger $activityLogger): JsonResponse
    {
        try {
            $perPage = $this->resolvePerPage();

            $queryBuilder = Query::searchViaRequest()
                ->searchNameOrConcepts($request->query('search_term'))
                ->filterViaRequest()
                ->applySorting('created_at', 'desc')
                ->with([
                    'tasks.collection.custodian.network',
                    'tasks.result',
                    'tasks.latestRun',
                ])
                ->where('user_id', Auth::id())
                ->whereHas('tasks', function ($query) {
                    $query->where('task_type', TaskType::A);
                });

            $paginatedQueries = $queryBuilder->paginate($perPage);

            $activityLogger->viewed('queries', null, [
                'filters' => $request->all(),
                'result' => [
                    'total' => $paginatedQueries->total(),
                    'returned' => $paginatedQueries->count(),
                    'page' => $paginatedQueries->currentPage(),
                    'per_page' => $paginatedQueries->perPage(),
                ],
            ]);

            return $this->OKResponse($paginatedQueries);
        } catch (AuthorizationException $e) {
            return $this->ForbiddenResponse();
        } catch (\Throwable $e) {
            \Log::error('QueryController@index - failed: ' .
                json_encode($request->all()) . ' (exception: ' . $e->getMessage() . ')');
            return $this->ErrorResponse($e->getMessage());
        }
    }

    /**
     * @OA\Get(
     *     path="/api/v1/queries/{key}",
     *     summary="Get a single query by id or pid",
     *     tags={"Queries"},
     *
     *     @OA\Parameter(
     *         name="key",
     *         in="path",
     *         description="Database id or public pid of the query",
     *         required=true,
     *
     *         @OA\Schema(type="string", example="1")
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Query record",
     *
     *         @OA\JsonContent(ref="#/components/schemas/Query")
     *     ),
     *
     *     @OA\Response(response=403, description="Forbidden"),
     *     @OA\Response(response=404, description="Not found")
     * )
     */
    public function show(
        ModelBackedRequest $request,
        ActivityLogger $activityLogger,
        mixed $key = null
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $query = Query::with([
                'tasks' => function ($taskQuery) {
                    $taskQuery
                        ->whereHas('collection', function ($collectionQuery) {
                            $collectionQuery
                                ->searchViaRequest();
                        })
                        // hack to allow applySorting to work on relationships
                        // - return to better optimise this?
                        // - I need to sort tasks (of a query) based on tasks.collection.name
                        // New requirement to also maybe default sort by the result count
                        // - doing this on the FE for now
                        ->leftJoin('collections as collection', 'collection.id', '=', 'tasks.collection_id')
                        ->select('tasks.*')
                        ->with([
                            'collection.latestDemographic',
                            'collection.custodian.network',
                            'result',
                            'latestRun'
                        ])
                        ->applySorting();
                },
            ])
                ->whereIdOrPid($key)
                ->firstOrFail();

            $this->authorize('view', $query);

            $activityLogger->viewed('queries', $query);

            return $this->OKResponse($query);
        } catch (AuthorizationException $e) {
            return $this->ForbiddenResponse();
        } catch (\Throwable $e) {
            \Log::error('QueryController@show - failed: ' . json_encode($validated));

            return $this->ErrorResponse($e->getMessage());
        }
    }

    /**
     * @OA\Post(
     *     path="/api/v1/queries",
     *     summary="Create and submit a new query",
     *     tags={"Queries"},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(ref="#/components/schemas/Query")
     *     ),
     *
     *     @OA\Response(
     *         response=201,
     *         description="Created and submitted query result",
     *
     *         @OA\JsonContent(ref="#/components/schemas/Query")
     *     ),
     *
     *     @OA\Response(response=422, description="Validation error"),
     *     @OA\Response(response=429, description="Monthly query limit reached"),
     *     @OA\Response(response=500, description="Server error")
     * )
     */
    public function store(
        ModelBackedRequest $request,
        ActivityLogger $activityLogger,
        QueryRateLimiter $rateLimiter
    ): JsonResponse {
        $validated = $request->validated();

        try {
            if ($rateLimiter->hasReachedMonthlyLimit(Auth::user())) {
                $activityLogger->custom('queries', 'rate_limit_exceeded', null, [
                    'monthly_limit' => config('api.monthly_query_limit'),
                ]);

                return $this->TooManyRequestsResponse();
            }

            $result = app(QuerySubmissionService::class)
                ->handle($validated, Auth::id());

            $query = Query::where('pid', $result['query_pid'] ?? null)->first();

            if ($query) {
                $activityLogger->created('queries', $query, [
                    'tasks' => [
                        'task_count' => $result['task_count'] ?? null,
                        'task_pids' => $result['task_pids'] ?? [],
                    ],
                ]);
            }

            return $this->CreatedResponse($result);
        } catch (AuthorizationException $e) {
            return $this->ForbiddenResponse();
        } catch (\Throwable $e) {
            \Log::error('QueryController@store - failed: ' . json_encode($validated));

            return $this->ErrorResponse($e->getMessage());
        }
    }

    /**
     * @OA\Put(
     *     path="/api/v1/queries/{key}",
     *     summary="Update an existing query (by id or pid)",
     *     tags={"Queries"},
     *
     *     @OA\Parameter(
     *         name="key",
     *         in="path",
     *         description="Database id or public pid of the query",
     *         required=true,
     *
     *         @OA\Schema(type="string", example="col_abc123")
     *     ),
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(ref="#/components/schemas/Query")
     *     ),
     *
     *     @OA\Response(response=200, description="Updated query", @OA\JsonContent(ref="#/components/schemas/Query")),
     *     @OA\Response(response=404, description="Not found"),
     *     @OA\Response(response=422, description="Validation error")
     * )
     */
    public function update(
        ModelBackedRequest $request,
        ActivityLogger $activityLogger,
        mixed $key = null,
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $query = Query::whereIdOrPid($key)
                ->firstOrFail();

            $this->authorize('update', $query);

            $before = $query->only(array_keys($validated));
            if ($query->update($validated)) {
                $query->refresh();

                $activityLogger->updated(
                    'queries',
                    $query,
                    $before,
                    $query->only(array_keys($validated))
                );

                return $this->OKResponse($query);
            }

            return $this->ErrorResponse();
        } catch (AuthorizationException $e) {
            return $this->ForbiddenResponse();
        } catch (\Throwable $e) {
            \Log::error('QueryController@update - failed: ' .
                json_encode($validated) . ' (exception: ' .
                $e->getMessage() . ')');

            return $this->NotFoundResponse();
        }
    }

    /**
     * @OA\Delete(
     *     path="/api/v1/queries/{key}",
     *     summary="Delete a query by id or pid",
     *     tags={"Queries"},
     *
     *     @OA\Parameter(
     *         name="key",
     *         in="path",
     *         description="Database id or public pid of the query",
     *         required=true,
     *
     *         @OA\Schema(type="string", example="1")
     *     ),
     *
     *     @OA\Response(response=200, description="Deleted"),
     *     @OA\Response(response=404, description="Not found")
     * )
     */
    public function destroy(
        ModelBackedRequest $request,
        ActivityLogger $activityLogger,
        mixed $key = null,
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $query = Query::whereIdOrPid($key)
                ->firstOrFail();

            $this->authorize('delete', $query);

            if ($query->delete()) {
                $activityLogger->deleted('queries', $query);

                return $this->OKResponse([]);
            }

            return $this->ErrorResponse();
        } catch (AuthorizationException $e) {
            return $this->ForbiddenResponse();
        } catch (\Throwable $e) {
            \Log::error('QueryController@destroy/' . $validated['id'] . ' - failed: ' .
                json_encode($validated) . ' (exception: ' . $e->getMessage() . ')');

            return $this->NotFoundResponse();
        }
    }

    public function destroyBulk(Request $request, ActivityLogger $activityLogger): JsonResponse
    {
        $input = $request->validate(app(Query::class)->getValidationRules('deletebulk'));

        try {
            Query::whereIn('pid', $input['keys'])->delete();

            $activityLogger->custom('queries', 'deleted', null, [
                'query_pids' => $input['keys'],
                'result' => [
                    'total' => count($input['keys']),
                ],
            ]);

            return $this->OKResponse([]);
        } catch (\Throwable $e) {
            \Log::error('QueryController@destroyBulk - failed: ' .
                json_encode($input) . ' (exception: ' . $e->getMessage() . ')');

            return $this->ErrorResponse();
        }
    }

    /**
     * @OA\Post(
     *     path="/api/v1/queries/translate/{context}",
     *     summary="Translate a raw query definition into a specific query context format, without submitting it",
     *     tags={"Queries"},
     *
     *     @OA\Parameter(
     *         name="context",
     *         in="path",
     *         description="Query context slug",
     *         required=true,
     *
     *         @OA\Schema(type="string", enum={"bunny", "beacon"}, example="bunny")
     *     ),
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(
     *             type="object",
     *             required={"definition"},
     *
     *             @OA\Property(
     *                 property="definition",
     *                 type="array",
     *                 description="Structured query definition (same shape as Query::definition)",
     *
     *                 @OA\Items(type="object")
     *             )
     *         )
     *     ),
     *
     *     @OA\Response(response=200, description="Translated query context"),
     *     @OA\Response(response=422, description="Validation error, or unsupported context"),
     *     @OA\Response(response=500, description="Server error")
     * )
     */
    public function translate(Request $request, QueryContextManager $contextManager, string $context): JsonResponse
    {
        $contextType = QueryContextType::tryFrom($context);
        if (! $contextType) {
            return $this->ValidationErrorResponse([
                'context' => [sprintf(
                    'Unsupported query context "%s". Supported: %s',
                    $context,
                    implode(', ', array_column(QueryContextType::cases(), 'value'))
                )],
            ]);
        }

        $validated = $request->validate([
            'definition' => 'required|array',
        ]);

        try {
            $translated = $contextManager->handle(
                $validated['definition'],
                $contextType,
                Feature::active('flatten-nested-groups')
            );

            return $this->OKResponse($translated);
        } catch (\Throwable $e) {
            \Log::error('QueryController@translate/' . $context . ' - failed: ' . json_encode($validated) . ' (exception: ' . $e->getMessage() . ')');

            return $this->ErrorResponse($e->getMessage());
        }
    }

    /**
     * @OA\Get(
     *     path="/api/v1/queries/{pid}/download",
     *     summary="Download query results for a saved query",
     *     tags={"Queries"},
     *
     *     @OA\Parameter(
     *         name="pid",
     *         in="path",
     *         description="Public pid of the saved query",
     *         required=true,
     *
     *         @OA\Schema(type="string", example="qry_abc123")
     *     ),
     *
     *     @OA\Parameter(
     *         name="format",
     *         in="query",
     *         description="Output format (csv|json)",
     *         required=false,
     *
     *         @OA\Schema(type="string", example="csv")
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Streamed file download (binary)",
     *
     *         @OA\MediaType(
     *             mediaType="application/octet-stream"
     *         )
     *     ),
     *
     *     @OA\Response(response=404, description="Not found"),
     *     @OA\Response(response=500, description="Server error")
     * )
     */
    public function download(
        Request $request,
        ActivityLogger $activityLogger,
        string $pid,
        string $format = 'csv'
    ): StreamedResponse|BinaryFileResponse|JsonResponse {
        try {
            $queryBuilder = Query::searchViaRequest()
                ->filterViaRequest()
                ->with([
                    'tasks.collection.latestDemographic',
                    'tasks.result',
                ])
                ->where('pid', $pid)
                ->orderBy('created_at', 'desc');

            $queries = (clone $queryBuilder)->get();
            foreach ($queries as $query) {
                $this->authorize('download', $query);
            }

            $activityLogger->custom('queries', 'downloaded', null, [
                'filters' => $request->query(),
                'download' => [
                    'format' => $format,
                    'query_pids' => $queries->pluck('pid')->values()->all(),
                ],
            ]);

            unset($queries);

            return $queryBuilder->download($format);
        } catch (AuthorizationException $e) {
            return $this->ForbiddenResponse();
        } catch (\Throwable $e) {
            \Log::error('QueryController@download/' . $format . ' - failed' .
                ' (exception: ' . $e->getMessage() . ')');

            return $this->ErrorResponse();
        }
    }

    public function duplicateAndReRun(
        ModelBackedRequest $request,
        ActivityLogger $activityLogger,
        QueryRateLimiter $rateLimiter,
        mixed $key = null
    ): JsonResponse {
        $validated = $request->validated();
        $query = null;
        $data = [];

        try {
            $query = Query::with('tasks.collection')
                ->whereIdOrPid($key)
                ->first();

            if (! $query) {
                return $this->NotFoundResponse();
            }

            $this->authorize('view', $query);

            if ($rateLimiter->hasReachedMonthlyLimit(Auth::user())) {
                $activityLogger->custom('queries', 'rate_limit_exceeded', $query, [
                    'monthly_limit' => config('api.monthly_query_limit'),
                ]);

                return $this->TooManyRequestsResponse();
            }

            $data['name'] = $query->name .= ' - ReRun (' . now()->format('Y-m-d H:i:s') . ')';
            $data['task_type'] = TaskType::A;
            $data['definition'] = $query->definition;
            $data['collection_filter'] = $query->tasks->pluck('collection.pid')->toArray();

            $result = app(QuerySubmissionService::class)
                ->handle($data, Auth::id());

            $activityLogger->custom('queries', 'cloned', $query, [
                'tasks' => [
                    'task_count' => $result['task_count'] ?? null,
                    'task_pids' => $result['task_pids'] ?? [],
                ],
            ]);

            return $this->OKResponse($result);
        } catch (AuthorizationException $e) {
            return $this->ForbiddenResponse();
        } catch (\Throwable $e) {
            \Log::error('QueryController@duplicateAndReRun/' . $validated['key'] . ' - failed: ' .
                json_encode($validated) . ' and duplicate: ' . json_encode($query) . ' (exception: ' . $e->getMessage() . ')');

            return $this->NotFoundResponse();
        }
    }
}
