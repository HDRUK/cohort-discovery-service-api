<?php

use App\Http\Controllers\Api\V1\AccessPolicyController;
use App\Http\Controllers\Api\V1\ApplicationController;
use App\Http\Controllers\Api\V1\ClickController;
use App\Http\Controllers\Api\V1\CodeController;
use App\Http\Controllers\Api\V1\CollectionConfigController;
use App\Http\Controllers\Api\V1\CollectionController;
use App\Http\Controllers\Api\V1\CollectionHealthController;
use App\Http\Controllers\Api\V1\CollectionHostController;
use App\Http\Controllers\Api\V1\CollectionTaskHistoryController;
use App\Http\Controllers\Api\V1\ConceptSetController;
use App\Http\Controllers\Api\V1\CustodianController;
use App\Http\Controllers\Api\V1\CustodianNetworkController;
use App\Http\Controllers\Api\V1\DistributionController;
use App\Http\Controllers\Api\V1\OmopController;
use App\Http\Controllers\Api\V1\OmopUnknownConceptController;
use App\Http\Controllers\Api\V1\OmopVocabularyVersionController;
use App\Http\Controllers\Api\V1\QueryController;
use App\Http\Controllers\Api\V1\QueryParserController;
use App\Http\Controllers\Api\V1\RegressionTestController;
use App\Http\Controllers\Api\V1\ServiceCallerController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\TermDirectoryController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\WorkgroupController;
use App\Http\Controllers\Api\V1\FeatureController;
use App\Http\Middleware\AuditRequests;
use App\Http\Middleware\CollectionHostBasicAuth;
use App\Http\Middleware\LogHttpRequests;
use App\Http\Middleware\ServiceAccountBasicAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Pennant\Middleware\EnsureFeaturesAreActive;

Route::middleware(['decode.jwt'])->group(function () {
    Route::get('v1/user', [UserController::class, 'getMe']);
});

// turning off cbac:admin
// - permissions to be fixed in DP-354
Route::middleware(['decode.jwt', /*'cbac:admin'*/])->group(function () {
    Route::post('/v1/applications', [ApplicationController::class, 'store']);

    Route::get('/v1/users', [UserController::class, 'index']);
    Route::get('/v1/users/{id}', [UserController::class, 'show']);
    Route::post('/v1/users/{id}/workgroup', [UserController::class, 'addToWorkgroup']);
    Route::delete('/v1/users/{id}/workgroup/{workgroupId}', [UserController::class, 'removeFromWorkgroup']);

    Route::get('/v1/workgroups', [WorkgroupController::class, 'index']);
    Route::get('/v1/workgroups/{id}', [WorkgroupController::class, 'show']);
    Route::post('/v1/workgroups', [WorkgroupController::class, 'store']);
    Route::put('/v1/workgroups/{id}', [WorkgroupController::class, 'update']);
    Route::delete('/v1/workgroups/{id}', [WorkgroupController::class, 'destroy']);

    Route::get('/v1/workgroups/search/users', [WorkgroupController::class, 'usersByWorkgroup']);

    Route::get('/v1/custodians', [CustodianController::class, 'index']);
    Route::get('/v1/custodians/{id}', [CustodianController::class, 'show'])->whereNumber('id');
    Route::get('/v1/custodians/{pid}', [CustodianController::class, 'show'])->whereUuid('pid');

    Route::post('/v1/custodians', [CustodianController::class, 'store']);
    Route::put('/v1/custodians/{id}', [CustodianController::class, 'update']);
    Route::delete('/v1/custodians/{id}', [CustodianController::class, 'destroy']);

    Route::get('/v1/admin/collections', [CollectionController::class, 'indexForAdmin']);
    Route::get('/v1/user/collections', [CollectionController::class, 'indexForUser']);

    Route::get('/v1/collection_hosts', [CollectionHostController::class, 'index']);
    Route::get('/v1/collection_hosts/{id}', [CollectionHostController::class, 'show']);
    Route::post('/v1/collection_hosts', [CollectionHostController::class, 'store']);
    Route::put('/v1/collection_hosts/{id}', [CollectionHostController::class, 'update']);
    Route::delete('/v1/collection_hosts/{id}', [CollectionHostController::class, 'destroy']);
    Route::put('/v1/collection_hosts/{id}/restore', [CollectionHostController::class, 'restore']);

    Route::get('/v1/custodians/{custodianPid}/collection_hosts', [CollectionHostController::class, 'indexByCustodian']);

    Route::get('/v1/custodians/{custodianPid}/collections', [CollectionController::class, 'indexByCustodian']);
    Route::post('/v1/custodians/{custodianPid}/collections', [CollectionController::class, 'storeByCustodian']);
    Route::post('/v1/collections/{collectionId}/workgroup', [CollectionController::class, 'addToWorkgroup']);
    Route::delete('/v1/collections/{collectionId}/workgroup/{workgroupId}', [CollectionController::class, 'removeFromWorkgroup']);

    // Custodian Network - guarded routes.
    Route::post('/v1/custodian_networks', [CustodianNetworkController::class, 'store']);
    Route::put('/v1/custodian_networks/{id}', [CustodianNetworkController::class, 'update']);
    Route::delete('/v1/custodian_networks/{id}', [CustodianNetworkController::class, 'destroy']);
    Route::post('/v1/custodians/{custodianId}/networks/{networkId}', [CustodianController::class, 'linkToNetwork']);
    Route::delete('/v1/custodians/{custodianId}/networks/{networkId}', [CustodianController::class, 'unlinkFromNetwork']);

    Route::get('/v1/features', [FeatureController::class, 'index']);
    Route::get('/v1/features/overrides', [FeatureController::class, 'overrides']);
    Route::put('/v1/features/{name}', [FeatureController::class, 'update']);
    Route::put('/v1/features/{name}/overrides', [FeatureController::class, 'replaceOverrides']);

    Route::get('/v1/access_policy', [AccessPolicyController::class, 'index']);
});


Route::prefix('v1/task')
    ->middleware([
        'throttle:polling',
        CollectionHostBasicAuth::class,
    ])
    ->controller(TaskController::class)
    ->group(function () {

        Route::get('/status/{collectionPid}', 'status')
            ->name('task.status');

        Route::get('/nextjob/{collectionPid}', 'nextJob')
            ->name('task.nextjob')
            ->withoutMiddleware([LogHttpRequests::class, AuditRequests::class]);

        Route::post('/result/{taskPid}/{collectionPid}', 'receiveResult')
            ->name('task.result');

    });

Route::middleware(['decode.jwt'])->group(function () {
    Route::get('/v1/task/{pid}', [TaskController::class, 'getTask']);
    Route::get('/v1/tasks', [TaskController::class, 'getTasks']);
    Route::get('/v1/admin/tasks', [TaskController::class, 'getAdminTasks']);
    Route::get('/v1/task/re-run/{pid}', [TaskController::class, 'cloneTask'])->whereUuid('pid');


    Route::get('/v1/queries/latest', [QueryController::class, 'getLatestQuery']);
    Route::get('/v1/queries', [QueryController::class, 'index']);
    Route::get('/v1/query/{id}', [QueryController::class, 'show'])->whereNumber('id');
    Route::get('/v1/query/{pid}', [QueryController::class, 'show'])->whereUuid('pid');
    Route::get('/v1/query/re-run/{id}', [QueryController::class, 'duplicateAndReRun'])->whereNumber('id');
    Route::get('/v1/query/re-run/{pid}', [QueryController::class, 'duplicateAndReRun'])->whereUuid('pid');
    Route::post('/v1/queries', [QueryController::class, 'store']);
    Route::put('/v1/query/{id}', [QueryController::class, 'update'])->whereNumber('id');
    Route::put('/v1/query/{pid}', [QueryController::class, 'update'])->whereUuid('pid');
    Route::delete('/v1/query/{id}', [QueryController::class, 'destroy'])->whereNumber('id');
    Route::delete('/v1/query/{pid}', [QueryController::class, 'destroy'])->whereUuid('pid');
    Route::post('/v1/queries/delete/bulk', [QueryController::class, 'destroyBulk']);
    Route::post('/v1/queries/translate/{context}', [QueryController::class, 'translate']);
    Route::get('/v1/queries/{pid}/download/{format}', [QueryController::class, 'download']);

    Route::post('/v1/clicks', [ClickController::class, 'store'])
        ->middleware(['throttle:click-tracking']);

    Route::get('/v1/concept_sets', [ConceptSetController::class, 'index']);
    Route::post('/v1/concept_sets', [ConceptSetController::class, 'store']);
    Route::get('/v1/concept_sets/{conceptSet}', [ConceptSetController::class, 'show']);
    Route::put('/v1/concept_sets/{conceptSet}', [ConceptSetController::class, 'update']);
    Route::delete('/v1/concept_sets/{conceptSet}', [ConceptSetController::class, 'destroy']);
    Route::delete('/v1/concept_sets/{conceptSet}/clear', [ConceptSetController::class, 'clear']);
    Route::post('/v1/concept_sets/{conceptSet}/attach/{conceptId}', [ConceptSetController::class, 'attachConcept']);
    Route::delete('/v1/concept_sets/{conceptSet}/detach/{conceptId}', [ConceptSetController::class, 'detachConcept']);

    Route::post('/v1/collections/process-latest-metadata', [CollectionController::class, 'processLatestMetadataFiles']);
    Route::get('/v1/collections', [CollectionController::class, 'index']);
    Route::get('/v1/collections/{id}', [CollectionController::class, 'show']);
    Route::post('/v1/collections', [CollectionController::class, 'store']);
    Route::put('/v1/collections/{id}', [CollectionController::class, 'update']);
    Route::delete('/v1/collections/{id}', [CollectionController::class, 'destroy']);
    Route::put('/v1/collections/{id}/transition_to', [CollectionController::class, 'transitionTo']);
    Route::put('/v1/collections/{id}/restore', [CollectionController::class, 'restore']);

    Route::get('/v1/collections/status/{status}', [CollectionController::class, 'getByStatus']);
    Route::get('/v1/collection/{pid}', [CollectionController::class, 'getCollection']);
    Route::get('/v1/collections/{pid}/details', [CollectionController::class, 'getCollectionDetails']);
    Route::get('/v1/collections/{pid}/concepts', [CollectionController::class, 'getCollectionConcepts']);
    Route::get('/v1/collections/{pid}/vocab-drift', [CollectionController::class, 'getCollectionVocabDrift']);
    Route::get('/v1/collections/{id}/health', [CollectionHealthController::class, 'show']);
    Route::get('/v1/collections/{id}/task-history', [CollectionTaskHistoryController::class, 'index']);
    Route::get('/v1/collection/{pid}/codes', [CodeController::class, 'getCollectionCodeStats']);

    Route::post('/v1/collection/{pid}/distributions/run-manually', [DistributionController::class, 'manuallyTriggeredRun'])->whereUuid('pid');


    Route::get('/v1/collection_config', [CollectionConfigController::class, 'index']);
    Route::get('/v1/collection_config/{id}', [CollectionConfigController::class, 'show']);
    Route::put('/v1/collection_config/{id}', [CollectionConfigController::class, 'update']);
    Route::post('/v1/collection_config', [CollectionConfigController::class, 'store']);
    Route::delete('/v1/collection_config/{id}', [CollectionConfigController::class, 'destroy']);

    Route::get('/v1/codes', [CodeController::class, 'getAllCodes']);
    Route::get('/v1/codes/stats', [CodeController::class, 'getCodeStats']);
    Route::get('/v1/codes/{domain}', [CodeController::class, 'getCodes']);

    Route::get('/v1/omop/concept/{concept_id}', [OmopController::class, 'getConcept']);
    Route::get('/v1/omop/{concept_id}/find_similar', [OmopController::class, 'getPeersAtLevel']);
    Route::post('/v1/omop/concepts/search', [OmopController::class, 'searchConcepts']);

    Route::get('/v1/term-directory', [TermDirectoryController::class, 'index']);

    Route::middleware(EnsureFeaturesAreActive::using('admin-omop-vocabulary'))->group(function () {
        Route::get('/v1/admin/omop/vocabulary-versions', [OmopVocabularyVersionController::class, 'index']);
        Route::get('/v1/admin/omop/vocabulary-versions/{id}', [OmopVocabularyVersionController::class, 'show'])->whereNumber('id');
        Route::get('/v1/admin/omop/vocabulary-versions/{id}/progress', [OmopVocabularyVersionController::class, 'progress'])->whereNumber('id');
        Route::post('/v1/admin/omop/vocabulary-versions/{id}/activate', [OmopVocabularyVersionController::class, 'activate'])->whereNumber('id');
        Route::post('/v1/admin/omop/vocabulary-versions', [OmopVocabularyVersionController::class, 'store']);
        Route::get('/v1/admin/omop/vocabulary-versions/{id}/chunks', [OmopVocabularyVersionController::class, 'chunks'])->whereNumber('id');
        Route::post('/v1/admin/omop/vocabulary-versions/{id}/complete-upload', [OmopVocabularyVersionController::class, 'completeUpload'])->whereNumber('id');
        Route::post('/v1/admin/omop/vocabulary-versions/{id}/cancel', [OmopVocabularyVersionController::class, 'cancel'])->whereNumber('id');
        Route::post('/v1/admin/omop/vocabulary-versions/{id}/retry', [OmopVocabularyVersionController::class, 'retry'])->whereNumber('id');
        Route::post('/v1/admin/omop/vocabulary-versions/{id}/rerun', [OmopVocabularyVersionController::class, 'rerun'])->whereNumber('id');
        Route::delete('/v1/admin/omop/vocabulary-versions/{id}', [OmopVocabularyVersionController::class, 'destroy'])->whereNumber('id');
        Route::get('/v1/admin/omop/vocabulary-versions/{id}/vocabularies', [OmopVocabularyVersionController::class, 'vocabularies'])->whereNumber('id');
        Route::get('/v1/admin/omop/vocabulary-versions/{id}/changes', [OmopVocabularyVersionController::class, 'changes'])->whereNumber('id');
        Route::get('/v1/admin/omop/vocabulary-versions/{id}/impact', [OmopVocabularyVersionController::class, 'impact'])->whereNumber('id');
        Route::get('/v1/admin/omop/unknown-concepts', [OmopUnknownConceptController::class, 'index']);
        Route::get('/v1/admin/omop/vocabulary-status', [OmopVocabularyVersionController::class, 'liveStatus']);
    });

    Route::post('/v1/parse-query', [QueryParserController::class, 'parse']);

    Route::get('/v1/admin/regression-tests', [RegressionTestController::class, 'indexForAdmin']);
    Route::get('/v1/user/regression-tests', [RegressionTestController::class, 'indexForUser']);
    Route::post('/v1/regression-tests', [RegressionTestController::class, 'store']);
    Route::get('/v1/regression-tests/{pid}', [RegressionTestController::class, 'show'])->whereUuid('pid');
    Route::put('/v1/regression-tests/{pid}', [RegressionTestController::class, 'update'])->whereUuid('pid');
    Route::delete('/v1/regression-tests/{pid}', [RegressionTestController::class, 'destroy'])->whereUuid('pid');
    Route::post('/v1/regression-tests/{pid}/run', [RegressionTestController::class, 'runAll'])->whereUuid('pid');
    Route::post('/v1/regression-tests/{pid}/run/{collectionPid}', [RegressionTestController::class, 'runSingle'])->whereUuid('pid')->whereUuid('collectionPid');


    // Custodian Networks - "public" routes.
    Route::get('/v1/custodian_networks', [CustodianNetworkController::class, 'index']);
    Route::get('/v1/custodian_networks/{id}', [CustodianNetworkController::class, 'show']);
    Route::get('/v1/custodian_networks/{id}/custodians', [CustodianNetworkController::class, 'custodians']);
});

Route::put('/v1/admin/omop/vocabulary-versions/{id}/files/{name}', [OmopVocabularyVersionController::class, 'uploadFile'])
    ->whereNumber('id')
    ->middleware(['signed:relative', EnsureFeaturesAreActive::using('admin-omop-vocabulary')])
    ->name('omop.vocabulary-versions.upload-file');

Route::prefix('auth')->group(function () {
    Route::get('/methods', [\App\Http\Controllers\Api\V1\AuthMethodsController::class, 'index']);
    Route::post('/login', [\App\Http\Controllers\Api\V1\LocalAuthController::class, 'login']);
    Route::post('/logout', [\App\Http\Controllers\Api\V1\LocalAuthController::class, 'logout']);
});

// External OIDC single sign-on (standalone mode only; 404 otherwise).
// State/nonce/PKCE live in cache, so no session middleware is needed.
Route::prefix('auth/sso')->controller(\App\Http\Controllers\Api\V1\SsoController::class)->group(function () {
    Route::get('/providers', 'providers');
    Route::get('/{provider}/redirect', 'redirect')->middleware('throttle:polling');
    Route::get('/{provider}/callback', 'callback')->middleware('throttle:polling');
    Route::post('/exchange', 'exchange')->middleware('throttle:polling');
    Route::get('/{provider}/logout', 'logout')->middleware('throttle:polling');
});

Route::get('/status', function (Request $request) {
    return response()->json([
        'message' => 'alive',
    ], 200);
});

Route::post('/v1/services/caller/{command}', [ServiceCallerController::class, 'dispatch'])
    ->middleware(['throttle:polling', ServiceAccountBasicAuth::class]);
