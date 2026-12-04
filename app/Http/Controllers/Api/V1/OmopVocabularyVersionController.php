<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OmopVocabularyImportChunkStatus;
use App\Enums\OmopVocabularyImportMode;
use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyVersionSource;
use App\Enums\OmopVocabularyVersionStatus;
use App\Exceptions\VocabularyImportException;
use App\Http\Controllers\Controller;
use App\Jobs\ActivateVocabularyVersion;
use App\Models\Collection;
use App\Models\OmopVocabularyConceptChange;
use App\Models\OmopVocabularyConceptImpact;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use App\Services\Activity\ActivityLogger;
use App\Services\OmopVocabulary\LiveVocabularyStatus;
use App\Services\OmopVocabulary\VocabularyDeltaCalculator;
use App\Services\OmopVocabulary\VocabularyFileStore;
use App\Services\OmopVocabulary\VocabularyImportCoordinator;
use App\Services\OmopVocabulary\VocabularyImportStarter;
use App\Services\OmopVocabulary\VocabularyVersionPresenter;
use App\Traits\HelperFunctions;
use App\Traits\Responses;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;

class OmopVocabularyVersionController extends Controller
{
    use AuthorizesRequests;
    use HelperFunctions;
    use Responses;

    private const BYTES_PER_MB = 1048576;

    private const ADDED_CHANGE = 'added';

    public function __construct(
        private VocabularyVersionPresenter $presenter,
        private VocabularyImportCoordinator $coordinator,
        private VocabularyImportStarter $starter,
        private VocabularyFileStore $store,
        private ActivityLogger $activityLogger
    ) {
    }

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $versions = OmopVocabularyVersion::with(['creator', 'activator', 'base'])
            ->orderByDesc('id')
            ->paginate($this->resolvePerPage())
            ->through(fn (OmopVocabularyVersion $version) => $this->presenter->present($version));

        return $this->OKResponse($versions);
    }

    public function liveStatus(LiveVocabularyStatus $liveStatus): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        return $this->OKResponse($liveStatus->describe());
    }

    public function show(int $id): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $version = $this->find($id);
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

    public function chunks(Request $request, int $id): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $request->validate([
            'status' => ['nullable', Rule::enum(OmopVocabularyImportChunkStatus::class)],
            'phase' => ['nullable', Rule::enum(OmopVocabularyImportPhase::class)],
        ]);

        if (! OmopVocabularyVersion::whereKey($id)->exists()) {
            return $this->NotFoundResponse();
        }

        $chunks = OmopVocabularyImportChunk::where('version_id', $id)
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->query('phase'), fn ($query, $phase) => $query->where('phase', $phase))
            ->orderBy('id')
            ->paginate($this->resolvePerPage())
            ->through(fn (OmopVocabularyImportChunk $chunk) => $this->presenter->chunk($chunk));

        return $this->OKResponse($chunks);
    }

    public function vocabularies(int $id): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $version = OmopVocabularyVersion::find($id);
        if ($version === null) {
            return $this->NotFoundResponse();
        }

        return $this->OKResponse($version->vocabularies ?? []);
    }

    public function changes(Request $request, int $id, VocabularyDeltaCalculator $deltaCalculator): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $request->validate([
            'change_type' => ['nullable', 'string', 'max:32'],
            'vocabulary_id' => ['nullable', 'string', 'max:255'],
            'domain_id' => ['nullable', 'string', 'max:255'],
            'q' => ['nullable', 'string', 'max:255'],
        ]);

        $version = OmopVocabularyVersion::find($id);
        if ($version === null) {
            return $this->NotFoundResponse();
        }

        if ($request->query('change_type') === self::ADDED_CHANGE) {
            return $this->addedConcepts($request, $version, $deltaCalculator);
        }

        $changes = OmopVocabularyConceptChange::where('version_id', $id)
            ->when($request->query('change_type'), fn ($query, $type) => $query->where('change_type', $type))
            ->when($request->query('vocabulary_id'), fn ($query, $vocabulary) => $query->where('vocabulary_id', $vocabulary))
            ->when($request->query('domain_id'), fn ($query, $domain) => $query->where('domain_id', $domain))
            ->when($request->query('q'), fn ($query, $search) => ctype_digit($search)
                ? $query->where('concept_id', (int) $search)
                : $query->where('concept_name', 'like', addcslashes($search, '%_\\').'%'))
            ->orderBy('id')
            ->paginate($this->resolvePerPage());

        $replacementNames = $this->conceptNames(
            $version,
            $changes->getCollection()->pluck('replacement_concept_id')->filter()->unique()->values()->all()
        );

        return $this->OKResponse($changes->through(
            fn (OmopVocabularyConceptChange $change) => $this->presenter->change($change, $replacementNames)
        ));
    }

    public function impact(Request $request, int $id): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $request->validate([
            'impact_type' => ['nullable', 'string', 'max:32'],
            'severity' => ['nullable', Rule::in(['high', 'medium', 'low'])],
        ]);

        if (! OmopVocabularyVersion::whereKey($id)->exists()) {
            return $this->NotFoundResponse();
        }

        $impacts = OmopVocabularyConceptImpact::where('version_id', $id)
            ->when($request->query('impact_type'), fn ($query, $type) => $query->where('impact_type', $type))
            ->when($request->query('severity'), fn ($query, $severity) => $query->where('severity', $severity))
            ->orderByRaw("FIELD(severity, 'high', 'medium', 'low')")
            ->orderByDesc('ncollections')
            ->orderBy('id')
            ->paginate($this->resolvePerPage());

        $collections = Collection::whereIn(
            'id',
            $impacts->getCollection()->pluck('collection_ids')->flatten()->unique()->values()->all()
        )->get(['id', 'pid', 'name'])->keyBy('id');

        return $this->OKResponse($impacts->through(
            fn (OmopVocabularyConceptImpact $impact) => $this->presenter->impact($impact, $collections)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('manage', OmopVocabularyVersion::class);

        $validated = $request->validate([
            'label' => ['required', 'string', 'max:255'],
            'mode' => ['required', Rule::enum(OmopVocabularyImportMode::class)],
            'base_version_id' => ['nullable', 'integer'],
            'chunk_size_mb' => ['nullable', 'integer', 'min:4', 'max:256'],
            'files' => ['required', 'array', 'min:1'],
            'files.*.name' => ['required', 'string', 'max:255'],
            'files.*.size_bytes' => ['required', 'integer', 'min:0'],
        ]);

        if (! $this->store->supportsSignedUploads() && app()->isProduction()) {
            return $this->OKResponse([
                'version' => null,
                'upload' => [
                    'strategy' => 'cli',
                    'cli_command' => 'php artisan app:import-omop-vocabs <path> --mode='.$validated['mode']
                        .' --label='.escapeshellarg($validated['label']),
                ],
            ]);
        }

        try {
            $version = $this->starter->create(
                $validated['label'],
                OmopVocabularyImportMode::from($validated['mode']),
                $validated['base_version_id'] ?? null,
                $validated['chunk_size_mb'] ?? null,
                $validated['files'],
                OmopVocabularyVersionSource::UPLOAD,
                $this->store->diskName(),
                $this->store->newPrefix(),
                Auth::id()
            );
        } catch (VocabularyImportException $e) {
            return $this->importError($e);
        }

        $expiresAt = now()->addMinutes((int) config('omop.imports.upload_url_minutes'));
        $uploads = array_map(fn (array $file) => [
            'name' => $file['name'],
            'url' => $this->uploadUrl($version, $file['name'], $expiresAt),
            'method' => 'PUT',
            'headers' => ['Content-Type' => VocabularyFileStore::UPLOAD_CONTENT_TYPE],
        ], $version->recognisedFiles());

        $this->log($version, 'import_created');

        return $this->CreatedResponse([
            'version' => $this->presenter->present($version->load(['creator', 'activator', 'base'])),
            'upload' => [
                'strategy' => 'signed-put',
                'expires_at' => $expiresAt->toIso8601String(),
                'files' => $uploads,
            ],
        ]);
    }

    public function uploadFile(Request $request, int $id, string $name): JsonResponse
    {
        $version = OmopVocabularyVersion::find($id);
        if ($version === null || ! in_array($name, array_column($version->recognisedFiles(), 'name'), true)) {
            return $this->NotFoundResponse();
        }

        if ($version->status !== OmopVocabularyVersionStatus::UPLOADING) {
            return $this->conflict('not_uploading', "Version {$version->id} is {$version->status->value}, not uploading.");
        }

        $store = $this->store->forDisk($version->source_disk);
        if ($store->supportsSignedUploads()) {
            return $this->conflict('signed_uploads_only', "Version {$version->id} uploads straight to cloud storage.");
        }

        $store->putStream($version->source_prefix.'/'.$name, $request->getContent(true));

        return $this->OKResponse(['name' => $name]);
    }

    public function completeUpload(int $id): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $version = $this->find($id);
        if ($version === null) {
            return $this->NotFoundResponse();
        }

        $this->authorize('manage', OmopVocabularyVersion::class);

        if ($version->status !== OmopVocabularyVersionStatus::UPLOADING) {
            return $this->conflict('not_uploading', "Version {$version->id} is {$version->status->value}, not uploading.");
        }

        $problems = $this->uploadProblems($version);
        if ($problems !== []) {
            return $this->ValidationErrorResponse([
                'code' => 'upload_incomplete',
                'message' => 'Some files are missing or the wrong size.',
                'files' => $problems,
            ]);
        }

        $this->coordinator->queue($version);
        $this->log($version, 'upload_completed');

        return $this->AcceptedResponse($this->presenter->present($version->refresh()));
    }

    public function cancel(int $id): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $version = $this->find($id);
        if ($version === null) {
            return $this->NotFoundResponse();
        }

        $this->authorize('manage', OmopVocabularyVersion::class);

        if (! $version->status->canBeCancelled()) {
            return $this->conflict('not_cancellable', "Version {$version->id} is {$version->status->value} and can't be cancelled.");
        }

        $this->coordinator->cancel($version);
        $this->log($version, 'import_cancelled');

        return $this->OKResponse($this->presenter->present($version->refresh()));
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $validated = $request->validate([
            'chunk_size_mb' => ['nullable', 'integer', 'min:4', 'max:256'],
        ]);

        $version = $this->find($id);
        if ($version === null) {
            return $this->NotFoundResponse();
        }

        $this->authorize('manage', OmopVocabularyVersion::class);

        if ($version->status !== OmopVocabularyVersionStatus::FAILED) {
            return $this->conflict('not_retryable', "Only a failed import can be retried. Version {$version->id} is {$version->status->value}.");
        }

        $chunkSizeMb = $validated['chunk_size_mb'] ?? null;
        $this->coordinator->retry($version, $chunkSizeMb === null ? null : $chunkSizeMb * self::BYTES_PER_MB);
        $this->log($version, 'import_retried');

        return $this->AcceptedResponse($this->presenter->present($version->refresh()));
    }

    public function rerun(Request $request, int $id): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $validated = $request->validate([
            'mode' => ['required', Rule::enum(OmopVocabularyImportMode::class)],
            'base_version_id' => ['nullable', 'integer'],
            'chunk_size_mb' => ['nullable', 'integer', 'min:4', 'max:256'],
        ]);

        $original = $this->find($id);
        if ($original === null) {
            return $this->NotFoundResponse();
        }

        $this->authorize('manage', OmopVocabularyVersion::class);

        if ($original->status === OmopVocabularyVersionStatus::UPLOADING || $original->source_prefix === null) {
            return $this->conflict('not_rerunnable', "Version {$original->id} has no completed upload to re-run.");
        }

        if ($this->uploadProblems($original) !== []) {
            return $this->conflict('files_expired', "The uploaded files for version {$original->id} are no longer available. Upload them again.");
        }

        try {
            $version = $this->starter->rerun(
                $original,
                OmopVocabularyImportMode::from($validated['mode']),
                $validated['base_version_id'] ?? null,
                $validated['chunk_size_mb'] ?? null,
                Auth::id()
            );
        } catch (VocabularyImportException $e) {
            return $this->importError($e);
        }

        $this->coordinator->queue($version);
        $this->log($version, 'import_rerun', ['rerun_of_version_id' => $original->id]);

        return $this->AcceptedResponse($this->presenter->present($version->refresh()->load(['creator', 'activator', 'base'])));
    }

    public function destroy(int $id): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $version = $this->find($id);
        if ($version === null) {
            return $this->NotFoundResponse();
        }

        $this->authorize('manage', OmopVocabularyVersion::class);

        if (! $version->status->canBeDeleted()) {
            return $this->conflict('not_deletable', "Version {$version->id} is {$version->status->value} and can't be deleted.");
        }

        $this->log($version, 'version_deleted');
        $this->coordinator->delete($version);

        return $this->OKResponse(['id' => $id]);
    }

    public function activate(Request $request, int $id): JsonResponse
    {
        $this->authorize('viewAny', OmopVocabularyVersion::class);

        $version = $this->find($id);
        if ($version === null) {
            return $this->NotFoundResponse();
        }

        $this->authorize('activate', $version);

        if ($version->status === OmopVocabularyVersionStatus::ACTIVE) {
            return $this->conflict('already_active', "Version {$version->id} is already active.");
        }

        if (OmopVocabularyVersion::where('status', OmopVocabularyVersionStatus::ACTIVATING)->exists()) {
            return $this->conflict('activation_in_progress', 'Another vocabulary version is being activated.');
        }

        if (OmopVocabularyVersion::appendIsCopying()) {
            return $this->conflict('import_copying', 'An append import is copying its base version. Activate once it has finished copying.');
        }

        if (! $version->status->canBeActivated()) {
            return $this->conflict('not_activatable', "Version {$version->id} is {$version->status->value} and can't be activated.");
        }

        if (($version->impact_summary['requires_impact_confirmation'] ?? false) && ! $request->boolean('confirm_impact')) {
            return $this->ValidationErrorResponse([
                'code' => 'impact_confirmation_required',
                'message' => 'This version changes concepts used in live data. Review its impact and confirm to activate it.',
            ]);
        }

        $version->update(['error' => null]);
        ActivateVocabularyVersion::dispatch($version->id, Auth::id());

        $this->log($version, 'activation_requested');

        return $this->AcceptedResponse($this->presenter->present($version));
    }

    private function uploadUrl(OmopVocabularyVersion $version, string $name, \DateTimeInterface $expiresAt): string
    {
        if ($this->store->supportsSignedUploads()) {
            return $this->store->signedUploadUrl($version->source_prefix.'/'.$name, $expiresAt);
        }

        return rtrim(config('app.url'), '/').URL::temporarySignedRoute(
            'omop.vocabulary-versions.upload-file',
            $expiresAt,
            ['id' => $version->id, 'name' => $name],
            absolute: false
        );
    }

    private function find(int $id): ?OmopVocabularyVersion
    {
        return OmopVocabularyVersion::with(['creator', 'activator', 'base'])->find($id);
    }

    private function addedConcepts(Request $request, OmopVocabularyVersion $version, VocabularyDeltaCalculator $deltaCalculator): JsonResponse
    {
        $comparedTo = OmopVocabularyVersion::find($version->compared_to_version_id);
        if ($version->database_name === null || $version->compared_to_version_id === null || $comparedTo?->database_name === null) {
            return $this->conflict('not_comparable', "Version {$version->id} has no comparison to list added concepts from.");
        }

        $concepts = $deltaCalculator->addedConcepts($version->database_name, $comparedTo->database_name)
            ->select('n.concept_id', 'n.concept_name', 'n.vocabulary_id', 'n.domain_id')
            ->when($request->query('vocabulary_id'), fn ($query, $vocabulary) => $query->where('n.vocabulary_id', $vocabulary))
            ->when($request->query('domain_id'), fn ($query, $domain) => $query->where('n.domain_id', $domain))
            ->when($request->query('q'), fn ($query, $search) => ctype_digit($search)
                ? $query->where('n.concept_id', (int) $search)
                : $query->where('n.concept_name', 'like', addcslashes($search, '%_\\').'%'))
            ->orderBy('n.concept_id')
            ->paginate($this->resolvePerPage());

        return $this->OKResponse($concepts->through(fn (object $concept) => [
            'concept_id' => $concept->concept_id,
            'concept_name' => $concept->concept_name,
            'vocabulary_id' => $concept->vocabulary_id,
            'domain_id' => $concept->domain_id,
            'change_type' => self::ADDED_CHANGE,
            'changes' => null,
            'replacement_concept' => null,
        ]));
    }

    private function conceptNames(OmopVocabularyVersion $version, array $conceptIds): \Illuminate\Support\Collection
    {
        if ($conceptIds === [] || $version->database_name === null) {
            return collect();
        }

        return DB::table($version->database_name.'.concept')
            ->whereIn('concept_id', $conceptIds)
            ->pluck('concept_name', 'concept_id');
    }

    private function uploadProblems(OmopVocabularyVersion $version): array
    {
        $store = $this->store->forDisk($version->source_disk);
        $problems = [];

        foreach ($version->recognisedFiles() as $file) {
            $size = $store->size($version->source_prefix.'/'.$file['name']);
            if ($size !== $file['size_bytes']) {
                $problems[] = [
                    'name' => $file['name'],
                    'expected_bytes' => $file['size_bytes'],
                    'found_bytes' => $size,
                ];
            }
        }

        return $problems;
    }

    private function conflict(string $code, string $message): JsonResponse
    {
        return $this->ConflictResponse(['code' => $code, 'message' => $message]);
    }

    private function importError(VocabularyImportException $e): JsonResponse
    {
        return $this->ValidationErrorResponse(['code' => $e->reason, 'message' => $e->getMessage()]);
    }

    private function log(OmopVocabularyVersion $version, string $action, array $properties = []): void
    {
        $this->activityLogger->processed('omop_vocabulary', $version, array_merge([
            'action' => $action,
            'status' => $version->status->value,
        ], $properties));
    }
}
