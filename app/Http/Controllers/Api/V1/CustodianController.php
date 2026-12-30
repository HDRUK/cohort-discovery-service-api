<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ModelBackedRequest;
use App\Models\Custodian;
use App\Models\CustodianNetwork;
use App\Models\CustodianNetworkHasCustodian;
use App\Services\Activity\ActivityLogger;
use App\Traits\Responses;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @OA\Tag(
 *     name="Custodians",
 *     description="API Endpoints for managing custodians"
 * )
 */
class CustodianController extends Controller
{
    use Responses;
    use AuthorizesRequests;

    /**
     * @OA\Get(
     *     path="/api/v1/custodians",
     *     summary="Get all custodians",
     *     tags={"Custodians"},
     *
     *     @OA\Response(
     *         response=200,
     *         description="List of custodians",
     *
     *         @OA\JsonContent(type="array", @OA\Items(ref="#/components/schemas/Custodian"))
     *     )
     * )
     */
    public function index(ModelBackedRequest $request, ActivityLogger $activityLogger): JsonResponse
    {
        $this->authorize('viewAny', Custodian::class);

        $custodians = Custodian::with([
            'hosts',
            'network',
        ])
            ->searchViaRequest()
            ->applySorting()
            ->get();

        $activityLogger->viewed('custodians', null, [
            'filters' => $request->query(),
            'result' => [
                'total' => $custodians->count(),
                'custodian_ids' => $custodians->pluck('id')->values()->all(),
                'custodian_pids' => $custodians->pluck('pid')->values()->all(),
            ],
        ]);

        return $this->OKResponse($custodians);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/custodians/{id}",
     *     summary="Get a custodian by ID",
     *     tags={"Custodians"},
     *
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *
     *         @OA\Schema(type="integer")
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Custodian found",
     *
     *         @OA\JsonContent(ref="#/components/schemas/Custodian")
     *     ),
     *
     *     @OA\Response(
     *         response=404,
     *         description="Custodian not found"
     *     )
     * )
     */
    public function show(
        ModelBackedRequest $request,
        ActivityLogger $activityLogger,
        mixed $key = null,
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $custodian = Custodian::with([
                'hosts',
                'network',
            ])
                ->whereIdOrPid($key)
                ->firstOrFail();

            $this->authorize('view', $custodian);

            $activityLogger->viewed('custodians', $custodian, [
                'filters' => $request->query(),
            ]);

            return $this->OKResponse($custodian);
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->NotFoundResponse();
        }
    }

    /**
     * @OA\Post(
     *     path="/api/v1/custodians",
     *     summary="Create a new custodian",
     *     tags={"Custodians"},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(ref="#/components/schemas/Custodian")
     *     ),
     *
     *     @OA\Response(
     *         response=201,
     *         description="Custodian created",
     *
     *         @OA\JsonContent(ref="#/components/schemas/Custodian")
     *     ),
     *
     *     @OA\Response(
     *         response=422,
     *         description="Validation error"
     *     )
     * )
     */
    public function store(ModelBackedRequest $request, ActivityLogger $activityLogger): JsonResponse
    {
        $validated = $request->validated();
        $this->authorize('create', Custodian::class);

        try {
            $custodian = Custodian::create($validated);

            $activityLogger->created('custodians', $custodian);

            return $this->CreatedResponse($custodian);
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Log::error('CustodianController@store - failed: '.
                json_encode($validated).' (exception: '.$e->getMessage().')');

            return $this->ErrorResponse($e->getMessage());
        }
    }

    /**
     * @OA\Put(
     *     path="/api/v1/custodians/{id}",
     *     summary="Update a custodian",
     *     tags={"Custodians"},
     *
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *
     *         @OA\Schema(type="integer")
     *     ),
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(ref="#/components/schemas/Custodian")
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Custodian updated",
     *
     *         @OA\JsonContent(ref="#/components/schemas/Custodian")
     *     ),
     *
     *     @OA\Response(
     *         response=404,
     *         description="Custodian not found"
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Validation error"
     *     )
     * )
     */
    public function update(
        ModelBackedRequest $request,
        int $id,
        ActivityLogger $activityLogger
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $custodian = Custodian::findOrFail($validated['id']);
            $this->authorize('update', $custodian);

            $before = $custodian->only(array_keys($validated));

            $custodian->update($validated);
            $custodian->refresh();

            $activityLogger->updated(
                'custodians',
                $custodian,
                $before,
                $custodian->only(array_keys($validated))
            );

            return $this->OKResponse($custodian);
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Log::error('CustodianController@update - failed: '.
                json_encode($validated).' (exception: '.$e->getMessage().')');

            return $this->NotFoundResponse();
        }
    }

    /**
     * @OA\Delete(
     *     path="/api/v1/custodians/{id}",
     *     summary="Delete a custodian",
     *     tags={"Custodians"},
     *
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *
     *         @OA\Schema(type="integer")
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Custodian deleted"
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Custodian not found"
     *     )
     * )
     */
    public function destroy(
        ModelBackedRequest $request,
        int $id,
        ActivityLogger $activityLogger
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $custodian = Custodian::findOrFail($validated['id']);
            $this->authorize('delete', $custodian);

            $custodian->delete();

            $activityLogger->deleted('custodians', $custodian);

            return $this->OKResponse([]);
        } catch (AuthorizationException $e) {
            return $this->ForbiddenResponse();
        } catch (\Throwable $e) {
            \Log::error('CustodianController@update - failed: '.
                json_encode($validated).' (exception: '.$e->getMessage().')');

            return $this->ErrorResponse($e->getMessage());
        }
    }

    /**
     * @OA\Post(
     *     path="/api/v1/custodians/{custodianId}/networks/{networkId}",
     *     summary="Link a custodian to a network, removing it from any other network",
     *     tags={"Custodians"},
     *
     *     @OA\Parameter(
     *         name="custodianId",
     *         in="path",
     *         required=true,
     *
     *         @OA\Schema(type="integer")
     *     ),
     *
     *     @OA\Parameter(
     *         name="networkId",
     *         in="path",
     *         required=true,
     *
     *         @OA\Schema(type="integer")
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Custodian linked to the network",
     *
     *         @OA\JsonContent(ref="#/components/schemas/CustodianNetworkHasCustodian")
     *     ),
     *
     *     @OA\Response(response=400, description="Custodian or network not found"),
     *     @OA\Response(response=403, description="Admin only")
     * )
     */
    public function linkToNetwork(
        Request $request,
        int $custodianId,
        int $networkId,
        ActivityLogger $activityLogger
    ): JsonResponse {
        $this->authorize('manage', CustodianNetwork::class);

        try {
            $custodian = Custodian::findOrFail($custodianId);
            $network = CustodianNetwork::findOrFail($networkId);

            //note - for now, only allow a custodian to be in one custodian network
            //       by deleting it from other networks
            $removedLinks = CustodianNetworkHasCustodian::where('custodian_id', $custodian->id)
                ->where('network_id', '!=', $network->id)
                ->get(['id', 'network_id']);

            CustodianNetworkHasCustodian::whereKey($removedLinks->pluck('id'))
                ->delete();

            $link = CustodianNetworkHasCustodian::firstOrCreate([
                'custodian_id' => $custodian->id,
                'network_id' => $network->id,
            ]);

            $activityLogger->attached('custodians', $custodian, [
                'network' => [
                    'id' => $network->id,
                    'pid' => $network->pid,
                ],
                'result' => [
                    'removed_other_network_links' => $removedLinks->values()->all(),
                ],
            ]);

            return $this->OKResponse($link);
        } catch (\Throwable $e) {
            \Log::error('CustodianController@linkToNetwork - failed: (exception: '.$e->getMessage().')');

            return $this->BadRequestResponse();
        }
    }

    /**
     * @OA\Delete(
     *     path="/api/v1/custodians/{custodianId}/networks/{networkId}",
     *     summary="Unlink a custodian from a network",
     *     tags={"Custodians"},
     *
     *     @OA\Parameter(
     *         name="custodianId",
     *         in="path",
     *         required=true,
     *
     *         @OA\Schema(type="integer")
     *     ),
     *
     *     @OA\Parameter(
     *         name="networkId",
     *         in="path",
     *         required=true,
     *
     *         @OA\Schema(type="integer")
     *     ),
     *
     *     @OA\Response(response=200, description="Custodian unlinked from the network"),
     *     @OA\Response(response=400, description="Custodian or network not found"),
     *     @OA\Response(response=403, description="Admin only")
     * )
     */
    public function unlinkFromNetwork(
        Request $request,
        int $custodianId,
        int $networkId,
        ActivityLogger $activityLogger
    ): JsonResponse {
        $this->authorize('manage', CustodianNetwork::class);

        try {
            $custodian = Custodian::findOrFail($custodianId);
            $network = CustodianNetwork::findOrFail($networkId);

            $link = CustodianNetworkHasCustodian::firstOrCreate([
                'custodian_id' => $custodian->id,
                'network_id' => $network->id,
            ]);

            if ($link->delete()) {
                $activityLogger->detached('custodians', $custodian, [
                    'network' => [
                        'id' => $network->id,
                        'pid' => $network->pid,
                    ],
                ]);

                return $this->OKResponse([]);
            }

            return $this->BadRequestResponse();
        } catch (\Throwable $e) {
            \Log::error('CustodianController@unlinkFromNetwork - failed: (exception: '.$e->getMessage().')');

            return $this->BadRequestResponse();
        }
    }
}
