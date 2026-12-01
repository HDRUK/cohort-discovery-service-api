<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\DistributionUnknownConcept;
use App\Models\OmopVocabularyVersion;
use App\Services\OmopVocabulary\VocabularyVersionPresenter;
use App\Traits\HelperFunctions;
use App\Traits\Responses;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OmopUnknownConceptController extends Controller
{
    use AuthorizesRequests;
    use HelperFunctions;
    use Responses;

    public function __construct(private VocabularyVersionPresenter $presenter)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $validated = $request->validate([
            'collection_pid' => ['nullable', 'array'],
            'collection_pid.*' => ['string'],
        ]);

        $collectionIds = isset($validated['collection_pid'])
            ? Collection::whereIn('pid', $validated['collection_pid'])->pluck('id')->all()
            : null;

        $query = DistributionUnknownConcept::query()
            ->when($collectionIds !== null, fn ($query) => $query->whereIn('collection_id', $collectionIds));

        $ncollections = (clone $query)->distinct()->count('collection_id');

        $concepts = $query->orderByDesc('count')->orderBy('id')->paginate($this->resolvePerPage());

        $collections = Collection::whereIn('id', $concepts->getCollection()->pluck('collection_id')->unique()->values()->all())
            ->get(['id', 'pid', 'name'])
            ->keyBy('id');

        return $this->OKResponseExtended(
            $concepts->through(fn (DistributionUnknownConcept $concept) => $this->presenter->unknownConcept($concept, $collections)),
            'meta',
            ['ncollections' => $ncollections]
        );
    }
}
