<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OmopVocabularyVersionStatus;
use App\Http\Controllers\Controller;
use App\Jobs\ActivateVocabularyVersion;
use App\Models\OmopVocabularyVersion;
use App\Services\Activity\ActivityLogger;
use App\Services\OmopVocabulary\VocabularyVersionPresenter;
use App\Traits\HelperFunctions;
use App\Traits\Responses;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class OmopVocabularyVersionController extends Controller
{
    use AuthorizesRequests;
    use HelperFunctions;
    use Responses;

    public function __construct(private VocabularyVersionPresenter $presenter)
    {
    }

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $versions = OmopVocabularyVersion::with(['creator', 'activator'])
            ->orderByDesc('id')
            ->paginate($this->resolvePerPage())
            ->through(fn (OmopVocabularyVersion $version) => $this->presenter->present($version));

        return $this->OKResponse($versions);
    }

    public function show(int $id): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $version = OmopVocabularyVersion::with(['creator', 'activator'])->find($id);
        if ($version === null) {
            return $this->NotFoundResponse();
        }

        return $this->OKResponse($this->presenter->present($version));
    }

    public function progress(int $id): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $version = OmopVocabularyVersion::find($id);
        if ($version === null) {
            return $this->NotFoundResponse();
        }

        return $this->OKResponse($this->presenter->progress($version));
    }

    public function activate(int $id, ActivityLogger $activityLogger): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $version = OmopVocabularyVersion::with(['creator', 'activator'])->find($id);
        if ($version === null) {
            return $this->NotFoundResponse();
        }

        $this->authorize('activate', $version);

        if ($version->status === OmopVocabularyVersionStatus::ACTIVE) {
            return $this->ConflictResponse([
                'code' => 'already_active',
                'message' => "Version {$version->id} is already active.",
            ]);
        }

        if (OmopVocabularyVersion::where('status', OmopVocabularyVersionStatus::ACTIVATING)->exists()) {
            return $this->ConflictResponse([
                'code' => 'activation_in_progress',
                'message' => 'Another vocabulary version is being activated.',
            ]);
        }

        if (! $version->status->canBeActivated()) {
            return $this->ConflictResponse([
                'code' => 'not_activatable',
                'message' => "Version {$version->id} is {$version->status->value} and can't be activated.",
            ]);
        }

        $version->update(['error' => null]);
        ActivateVocabularyVersion::dispatch($version->id, Auth::id());

        $activityLogger->processed('omop_vocabulary', $version, [
            'action' => 'activation_requested',
            'status' => $version->status->value,
        ]);

        return $this->AcceptedResponse($this->presenter->present($version));
    }
}
