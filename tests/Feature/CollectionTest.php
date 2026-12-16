<?php

namespace Tests\Feature;

use Config;
use DB;
use Str;
use App\Models\Collection;
use App\Models\CollectionHost;
use App\Models\CollectionHostHasCollection;
use App\Models\CollectionMetadata;
use App\Models\CustodianHasUser;
use App\Models\Custodian;
use App\Models\Result;
use App\Models\Task;
use App\Models\TaskRun;
use App\Models\User;
use App\Models\UserHasWorkgroup;
use App\Models\Workgroup;
use App\Models\WorkgroupHasCollection;
use App\Services\Collections\CollectionPollRecorder;
use App\Services\QueryContext\QueryContextType;
use App\Models\CollectionActivityLog;
use App\Enums\MissingDataTable;
use App\Enums\TaskType;
use App\Jobs\TaskCleanupJob;
use App\Services\Submitters\TaskFailureRecorder;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\TestCase;

class CollectionTest extends TestCase
{
    private const BASE_URL = '/api/v1/collections';
    private const BASE_ADMIN_URL = '/api/v1/admin/collections';
    private const CUSTODIAN_BASE_URL = '/api/v1/custodians/%s/collections';
    private const USER_COLLECTIONS_URL = '/api/v1/user/collections';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        User::truncate();
        Custodian::truncate();
        CustodianHasUser::truncate();
        Collection::truncate();
        CollectionHost::truncate();
        CollectionHostHasCollection::truncate();
        UserHasWorkgroup::truncate();
        WorkgroupHasCollection::truncate();
        CollectionActivityLog::truncate();
        Task::truncate();
        TaskRun::truncate();
        Result::truncate();
        DB::table('result_files')->truncate();
        DB::table('distributions')->truncate();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $this->enableMiddleware();
        $this->user = User::factory()->create();
        $this->user->assignRole('admin');
    }

    public function test_it_can_list_collections(): void
    {
        $fakeGatewayTeamId = 1111;
        $anotherFakeGatewayTeamId = 2222;
        $custodian = Custodian::factory()->create([
            'external_custodian_id' => $fakeGatewayTeamId,
        ]);
        $this->user->custodians()->attach($custodian->id);

        $anotherCustodian = Custodian::factory()->create([
            'external_custodian_id' => $anotherFakeGatewayTeamId,
        ]);

        $collections = Collection::factory(5)->create([
            'custodian_id' => $custodian->id,
        ]);
        Collection::factory(5)->create([
            'custodian_id' => $anotherCustodian->id,
        ]);

        $this->attachMetadata($collections->first(), [
            'os' => 'Windows',
            'datamodel' => 'OMOP',
        ]);

        $response = $this->actingAsJwt(
            $this->user,
            []
        )
            ->getJson(sprintf(self::CUSTODIAN_BASE_URL, $custodian->pid));

        $response->assertStatus(200);
        $this->assertEquals(5, count($response->json('data.data')));

        $returned = collect($response->json('data.data'))
            ->firstWhere('id', $collections->first()->id);

        $this->assertNotNull($returned);
        $this->assertArrayHasKey('latest_metadata', $returned);
        $this->assertEquals('Windows', $returned['latest_metadata']['os']);
        $this->assertEquals('OMOP', $returned['latest_metadata']['datamodel']);

        $this->user->removeRole('admin');

        $response = $this->actingAsJwt(
            $this->user,
            []
        )
            ->getJson(sprintf(self::CUSTODIAN_BASE_URL, $anotherCustodian->pid));

        $response->assertStatus(403);
    }

    public function test_it_cannot_list_collections_without_correct_team_admin(): void
    {
        //note - using a new user here now
        // - a test is interfering but I cant see where
        // - something must be assigning $this->user an admin role
        // - using $this->user the test works on its own, but fails when the full suite runs
        $user = User::factory()->create();
        $fakeGatewayTeamId = 1111;
        $custodian = Custodian::factory()->create([
            'external_custodian_id' => $fakeGatewayTeamId,
        ]);

        Collection::factory(5)->create([
            'custodian_id' => $custodian->id,
        ]);

        $response = $this->actingAsJwt(
            $user,
            []
        )
            ->getJson(sprintf(self::CUSTODIAN_BASE_URL, $custodian->pid));

        $response->assertStatus(403);
    }

    public function test_it_can_get_by_status(): void
    {
        $this->disableObservers();

        Custodian::factory()->create();

        $activeCollections = Collection::factory()->count(3)->create();
        foreach ($activeCollections as $collection) {
            $collection->setState(Collection::STATUS_ACTIVE);
        }

        $draftCollections = Collection::factory()->count(2)->create();
        foreach ($draftCollections as $collection) {
            $collection->setState(Collection::STATUS_DRAFT);
        }

        $response = $this->actingAsJwt($this->user, [])
            ->getJson(self::BASE_URL . '/status/' . Collection::STATUS_ACTIVE);

        $response->assertStatus(200);

        $content = $response->json('data');

        $this->assertCount(3, $content['data']);

        foreach ($content['data'] as $c) {
            $this->assertSame(Collection::STATUS_ACTIVE, data_get($c, 'model_state.state.slug'));
        }

        $response = $this->actingAsJwt($this->user, [])
            ->getJson(self::BASE_URL . '/status/' . Collection::STATUS_DRAFT);

        $response->assertStatus(200);

        $content = $response->json('data');

        $this->assertCount(2, $content['data']);

        foreach ($content['data'] as $c) {
            $this->assertSame(Collection::STATUS_DRAFT, data_get($c, 'model_state.state.slug'));
        }
    }

    public function test_it_can_show_collections(): void
    {
        Custodian::factory()->create();

        Collection::factory(10)->create();
        $coll = Collection::inRandomOrder()->first();

        $this->attachMetadata($coll, [
            'os' => 'Ubuntu',
            'datamodel' => 'OMOP 5.4',
        ]);

        $response = $this->actingAsJwt(
            $this->user,
            []
        )
            ->getJson(self::BASE_URL.'/'.$coll->id);
        $response->assertStatus(200);

        $content = $response->json('data');

        $this->assertNotNull($content);
        $this->assertTrue($content['id'] === $coll->id);
        $this->assertTrue($content['name'] === $coll->name);

        $this->assertNotNull($content['latest_metadata']);
        $this->assertEquals('Ubuntu', $content['latest_metadata']['os']);
        $this->assertEquals('OMOP 5.4', $content['latest_metadata']['datamodel']);

        $this->user->removeRole('admin');

        CustodianHasUser::where('user_id', $this->user->id)->delete();

        $response = $this->actingAsJwt(
            $this->user,
            []
        )
            ->getJson(self::BASE_URL.'/'.$coll->id);
        $response->assertStatus(403);
    }

    public function test_it_can_transition_collections(): void
    {
        $this->disableObservers();

        $custodian = Custodian::factory()->create();

        $collection = Collection::factory()->create([
            'custodian_id' => $custodian->id,
        ]);

        $collection->setState(Collection::STATUS_DRAFT);
        $collection->refresh()->load('modelState.state');

        $response = $this->actingAsJwt(
            $this->user,
            []
        )->putJson(
            self::BASE_URL.'/'.$collection->id.'/transition_to',
            [
                'id' => $collection->id,
                'state' => Collection::STATUS_PENDING,
            ]
        );

        $response->assertStatus(200);
        $response->assertJsonPath('data.model_state.state.slug', Collection::STATUS_PENDING);

        $collection->refresh()->load('modelState.state');
        $this->assertSame(Collection::STATUS_PENDING, $collection->modelState->state->slug);

        $this->user->removeRole('admin');

        $response = $this->actingAsJwt(
            $this->user,
            []
        )->putJson(
            self::BASE_URL.'/'.$collection->id.'/transition_to',
            [
                'id' => $collection->id,
                'state' => Collection::STATUS_ACTIVE,
            ]
        );

        $response->assertStatus(403);
    }


    public function test_it_can_search_by_name(): void
    {
        Custodian::factory()->create();

        Collection::factory(10)->create();
        $coll = Collection::inRandomOrder()->first();

        $response = $this->actingAsJwt(
            $this->user,
            []
        )
            ->getJson(self::BASE_URL.'?name[]='.$coll->name);

        $response->assertStatus(200);

        $content = $response->json('data');

        $this->assertNotNull($content);
        $this->assertTrue(count($content) === 1);
        $this->assertTrue($content[0]['id'] === $coll->id);
        $this->assertTrue($content[0]['name'] === $coll->name);
    }

    public function test_it_can_sort(): void
    {
        Custodian::factory()->create();

        Collection::factory(10)->create();
        $response = $this->actingAsJwt(
            $this->user,
            []
        )
            ->getJson(self::BASE_URL.'?sort=name:asc');
        $response->assertStatus(200);

        $content = $response->json('data.*.name');
        $sortedArray = $content;

        sort($sortedArray, SORT_STRING);
        $this->assertEquals($sortedArray, $content);

        $response = $this->actingAsJwt(
            $this->user,
            []
        )
            ->getJson(self::BASE_URL.'?sort=name:desc');
        $response->assertStatus(200);

        $content = $response->json('data.*.name');
        $sortedArray = $content;

        rsort($sortedArray, SORT_STRING);

        $this->assertEquals($sortedArray, $content);
    }

    public function test_it_can_search_custodian_name(): void
    {
        $this->disableObservers();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        Custodian::truncate();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $custodian = Custodian::factory()->create([
            'name' => 'Custodian For Testing',
        ]);

        Custodian::factory(1)->create([
            'name' => 'Not A Custodian For Testing',
        ]);

        Collection::factory(1)->create([
            'custodian_id' => $custodian->id,
        ]);

        $response = $this->actingAsJwt(
            $this->user,
            []
        )
            ->getJson(self::BASE_URL.'?custodian_name=Custodian%20For%20Testing');
        $response->assertStatus(200);

        $content = $response->json('data');

        $this->assertTrue(count($content) > 0);
        $this->assertTrue($content[0]['id'] === $custodian->id);
    }

    public function test_it_can_filter_collections(): void
    {
        Custodian::factory()->create();

        $collections = [
            [
                'name' => 'Collection One',
                'url' => fake()->url,
                'pid' => Str::uuid(),
                'type' => QueryContextType::Bunny,
                'custodian_id' => 1,
                'status' => 1,
            ],
            [
                'name' => 'Collection Two',
                'url' => fake()->url,
                'pid' => Str::uuid(),
                'type' => QueryContextType::Bunny,
                'custodian_id' => 1,
                'status' => 0,
            ],
            [
                'name' => 'Collection Three',
                'url' => fake()->url,
                'pid' => Str::uuid(),
                'type' => QueryContextType::Bunny,
                'custodian_id' => 1,
                'status' => 1,
            ],
            [
                'name' => 'Collection Four',
                'url' => fake()->url,
                'pid' => Str::uuid(),
                'type' => QueryContextType::Bunny,
                'custodian_id' => 1,
                'status' => 0,
            ],
        ];

        foreach ($collections as $c) {
            Collection::factory()->create($c);
        }

        $response = $this->actingAsJwt(
            $this->user,
            []
        )
            ->get(self::BASE_URL.'?status__gt=0');
        $response->assertStatus(200);

        $content = $response->json();

        $this->assertIsArray($content['data']);
        $this->assertCount(2, $content['data']);
        foreach ($content['data'] as $d) {
            $this->assertEquals(1, $d['status']);
        }
    }

    /**
     * Once standalone mode was completed, the initial test_it_can_list_collections
     * test failed on decoding jwt and checking claims. The following tests are to
     * cover edge-cases of both standalone and integrated modes.
     */
    public function test_it_can_list_collections_standalone_mode(): void
    {
        Config::set('system.operation_mode', 'standalone');

        $fakeGatewayTeamId = 1111;
        $anotherFakeGatewayTeamId = 2222;
        $custodian = Custodian::factory()->create([
            'external_custodian_id' => $fakeGatewayTeamId,
        ]);

        $anotherCustodian = Custodian::factory()->create([
            'external_custodian_id' => $anotherFakeGatewayTeamId,
        ]);

        Collection::factory(5)->create([
            'custodian_id' => $custodian->id,
        ]);
        Collection::factory(5)->create([
            'custodian_id' => $anotherCustodian->id,
        ]);

        $overrides = [
            'user' => [
                'workgroups' => [
                    [
                        'id' => 1,
                        'name' => 'cohort-admin',
                    ]
                ],
                'cohort_admin_teams' => [
                    [
                        'id' => $fakeGatewayTeamId,
                        'name' => $custodian->name,
                    ],
                ],
            ],
        ];

        $response = $this->actingAsJwt(
            $this->user,
            $overrides
        )
            ->getJson(sprintf(self::CUSTODIAN_BASE_URL, $custodian->pid));

        $response->assertStatus(200);
        $this->assertEquals(5, count($response->json('data.data')));

        $this->user->removeRole('admin');

        $response = $this->actingAsJwt(
            $this->user,
            $overrides
        )
            ->getJson(sprintf(self::CUSTODIAN_BASE_URL, $anotherCustodian->pid));

        $response->assertStatus(403);
    }

    public function test_it_can_filter_by_model_state(): void
    {
        $this->disableObservers();

        $fakeGatewayTeamId = 1111;

        $custodian = Custodian::factory()->create([
            'external_custodian_id' => $fakeGatewayTeamId,
        ]);

        $collection = Collection::factory()->create([
            'custodian_id' => $custodian->id,
        ]);

        $collection->setState(Collection::STATUS_SUSPENDED);
        $collection->refresh()->load('modelState.state');

        $overrides = [
            'user' => [
                'workgroups' => [[
                    'id' => 1,
                    'name' => 'cohort-admin',
                ]],
                'cohort_admin_teams' => [
                    [
                        'id' => $fakeGatewayTeamId,
                        'name' => $custodian->name,
                    ],
                ],
            ],
        ];

        $response = $this->actingAsJwt(
            $this->user,
            $overrides
        )->getJson(sprintf(self::CUSTODIAN_BASE_URL, $custodian->pid) . '?state=active');

        $response->assertStatus(200);
        $content = $response->json('data.data');
        $this->assertCount(0, $content);

        $collection->setState(Collection::STATUS_ACTIVE);
        $collection->refresh()->load('modelState.state');

        $response = $this->actingAsJwt(
            $this->user,
            $overrides
        )->getJson(sprintf(self::CUSTODIAN_BASE_URL, $custodian->pid) . '?state=active');

        $response->assertStatus(200);
        $content = $response->json('data.data');
        $this->assertCount(1, $content);
        $this->assertSame($collection->id, $content[0]['id']);
    }

    public function test_it_can_add_and_remove_collections_from_workgroups(): void
    {
        $fakeGatewayTeamId = 1111;
        $custodian = Custodian::factory()->create([
            'external_custodian_id' => $fakeGatewayTeamId,
        ]);

        $collections = Collection::factory(5)->create([
            'custodian_id' => $custodian->id,
        ]);

        $overrides = [
            'user' => [
                'workgroups' => [[
                    'id' => 1,
                    'name' => 'cohort-admin',
                ]],
                'cohort_admin_teams' => [
                    [
                        'id' => $fakeGatewayTeamId,
                        'name' => $custodian->name,
                    ],
                ],
            ],
        ];
        $coll = $collections->random();
        $existingCollWorkgroupIds = WorkgroupHasCollection::where(['collection_id' => $coll->id])->select('workgroup_id')->get();
        $workgroup = Workgroup::whereNotIn('id', $existingCollWorkgroupIds)->inRandomOrder()->first();

        $initialNumLinkedWorkgroups = count($coll->workgroups);
        $response = $this->actingAsJwt(
            $this->user,
            $overrides
        )
            ->postJson(self::BASE_URL.'/'.$coll->id.'/workgroup', [
                'workgroup_id' => $workgroup->id,
            ]);
        $response->assertStatus(200);

        $response = $this->actingAsJwt(
            $this->user,
            $overrides
        )
            ->getJson(self::BASE_URL.'/'.$coll->id);
        $response->assertStatus(200);

        $this->assertEquals($initialNumLinkedWorkgroups + 1, count($response->json('data.workgroups')));

        $response = $this->actingAsJwt(
            $this->user,
            $overrides
        )
            ->deleteJson(self::BASE_URL.'/'.$coll->id.'/workgroup/'.$workgroup->id, []);
        $response->assertStatus(200);

        $response = $this->actingAsJwt(
            $this->user,
            $overrides
        )
            ->getJson(self::BASE_URL.'/'.$coll->id);

        $response->assertStatus(200);
        $this->assertEquals($initialNumLinkedWorkgroups, count($response->json('data.workgroups')));
    }

    public function test_non_admin_cannot_add_a_collection_to_a_workgroup(): void
    {
        $collection = Collection::factory()->create([
            'custodian_id' => Custodian::factory()->create()->id,
        ]);
        $workgroup = Workgroup::first();
        $nonAdmin = User::factory()->create();

        $this->actingAsJwt($nonAdmin, [])
            ->postJson(self::BASE_URL.'/'.$collection->id.'/workgroup', [
                'workgroup_id' => $workgroup->id,
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('workgroup_has_collection', [
            'collection_id' => $collection->id,
            'workgroup_id' => $workgroup->id,
        ]);
    }

    public function test_custodian_member_cannot_add_their_collection_to_a_workgroup(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $workgroup = Workgroup::first();
        $member = User::factory()->create();
        $member->custodians()->attach($custodian->id);

        $this->actingAsJwt($member, [])
            ->postJson(self::BASE_URL.'/'.$collection->id.'/workgroup', [
                'workgroup_id' => $workgroup->id,
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('workgroup_has_collection', [
            'collection_id' => $collection->id,
            'workgroup_id' => $workgroup->id,
        ]);
    }

    public function test_non_admin_cannot_remove_a_collection_from_a_workgroup(): void
    {
        $collection = Collection::factory()->create([
            'custodian_id' => Custodian::factory()->create()->id,
        ]);
        $workgroup = Workgroup::first();
        WorkgroupHasCollection::create([
            'collection_id' => $collection->id,
            'workgroup_id' => $workgroup->id,
        ]);
        $nonAdmin = User::factory()->create();

        $this->actingAsJwt($nonAdmin, [])
            ->deleteJson(self::BASE_URL.'/'.$collection->id.'/workgroup/'.$workgroup->id)
            ->assertStatus(403);

        $this->assertDatabaseHas('workgroup_has_collection', [
            'collection_id' => $collection->id,
            'workgroup_id' => $workgroup->id,
        ]);
    }

    public function test_it_can_list_all_collections_as_admin_only(): void
    {
        $custodian = Custodian::factory()->create();
        $anotherCustodian = Custodian::factory()->create();

        Collection::factory(5)->create(['custodian_id' => $custodian->id]);
        Collection::factory(5)->create(['custodian_id' => $anotherCustodian->id]);

        // Global admin can list all 10 collections
        $response = $this->actingAsJwt($this->user, [])
            ->getJson(self::BASE_ADMIN_URL);

        $response->assertStatus(200);
        $this->assertEquals(10, count($response->json('data.data')));

        // Non-admin cannot use this endpoint
        $nonAdmin = User::factory()->create();

        $response = $this->actingAsJwt($nonAdmin, [])
            ->getJson(self::BASE_ADMIN_URL);

        $response->assertStatus(403);
    }

    public function test_admin_collection_list_reports_bunny_failures_and_ignores_blocked_tasks(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);

        $answered = $this->makeATask($collection, 1, Carbon::now()->subHours(3));
        $this->makeResult($answered, 'ok');

        $failedByBunny = $this->makeATask($collection, 3, Carbon::now()->subHours(2), failed: true);

        $blocked = Task::factory()->create([
            'collection_id' => $collection->id,
            'task_type' => TaskType::A,
            'created_at' => Carbon::now()->subHour(),
        ]);
        app(TaskFailureRecorder::class)->failWithReasons($blocked, [MissingDataTable::Specimen->reason()]);

        $response = $this->actingAsJwt($this->user, [])
            ->getJson(self::BASE_ADMIN_URL.'?pid='.$collection->pid);

        $response->assertStatus(200);
        $row = collect($response->json('data.data'))->firstWhere('id', $collection->id);

        $this->assertSame((string) $answered->pid, $row['last_successful_query']['pid']);
        $this->assertSame((string) $failedByBunny->pid, $row['last_query']['pid']);
        $this->assertNotNull($row['last_query']['failed_at']);
    }

    public function test_admin_collection_list_reports_a_timed_out_task_no_bunny_claimed_as_the_last_query(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);

        $answered = $this->makeATask($collection, 1, Carbon::now()->subHours(3));
        $this->makeResult($answered, 'ok');

        // An offline BUNNY never claims the task, so the cleanup job times it out with no attempts.
        $timedOut = Task::factory()->create([
            'collection_id' => $collection->id,
            'task_type' => TaskType::A,
            'created_at' => Carbon::now()->subHours(2),
        ]);
        (new TaskCleanupJob())->handle();

        $response = $this->actingAsJwt($this->user, [])
            ->getJson(self::BASE_ADMIN_URL.'?pid='.$collection->pid);

        $response->assertStatus(200);
        $row = collect($response->json('data.data'))->firstWhere('id', $collection->id);

        $this->assertSame((string) $answered->pid, $row['last_successful_query']['pid']);
        $this->assertSame((string) $timedOut->pid, $row['last_query']['pid']);
        $this->assertNotNull($row['last_query']['failed_at']);
    }

    public function test_admin_collection_list_hides_host_credentials(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $host = $this->linkHost($collection, CollectionHost::factory()->create(['custodian_id' => $custodian->id]));

        $response = $this->actingAsJwt($this->user, [])
            ->getJson(self::BASE_ADMIN_URL);

        $response->assertStatus(200)
            ->assertJsonPath('data.data.0.host.id', $host->id)
            ->assertJsonMissingPath('data.data.0.host.client_id')
            ->assertJsonMissingPath('data.data.0.host.client_secret');
    }

    public function test_custodian_collection_list_hides_host_credentials_from_a_member(): void
    {
        $this->user->removeRole('admin');
        $custodian = Custodian::factory()->create();
        $this->user->custodians()->attach($custodian->id);
        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $host = $this->linkHost($collection, CollectionHost::factory()->create(['custodian_id' => $custodian->id]));

        $response = $this->actingAsJwt($this->user, [])
            ->getJson(sprintf(self::CUSTODIAN_BASE_URL, $custodian->pid));

        $response->assertStatus(200)
            ->assertJsonPath('data.data.0.host.id', $host->id)
            ->assertJsonMissingPath('data.data.0.host.client_id')
            ->assertJsonMissingPath('data.data.0.host.client_secret');
    }

    public function test_custodian_collection_list_hides_host_credentials_from_an_admin(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $host = $this->linkHost($collection, CollectionHost::factory()->create(['custodian_id' => $custodian->id]));

        $response = $this->actingAsJwt($this->user, [])
            ->getJson(sprintf(self::CUSTODIAN_BASE_URL, $custodian->pid));

        $response->assertStatus(200)
            ->assertJsonPath('data.data.0.host.id', $host->id)
            ->assertJsonMissingPath('data.data.0.host.client_id')
            ->assertJsonMissingPath('data.data.0.host.client_secret');
    }

    public function test_it_returns_one_host_object_per_collection(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $host = $this->linkHost($collection, CollectionHost::factory()->create(['custodian_id' => $custodian->id]));

        $this->actingAsJwt($this->user, [])
            ->getJson(self::BASE_ADMIN_URL)
            ->assertStatus(200)
            ->assertJsonPath('data.data.0.host.id', $host->id)
            ->assertJsonPath('data.data.0.host.name', $host->name);
    }

    public function test_it_returns_null_host_for_a_collection_without_one(): void
    {
        Collection::factory()->create(['custodian_id' => Custodian::factory()->create()->id]);

        $response = $this->actingAsJwt($this->user, [])
            ->getJson(self::BASE_ADMIN_URL)
            ->assertStatus(200);

        $this->assertArrayHasKey('host', $response->json('data.data.0'));
        $this->assertNull($response->json('data.data.0.host'));
    }

    public function test_it_rejects_a_second_host_for_a_collection(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $this->linkHost($collection, CollectionHost::factory()->create(['custodian_id' => $custodian->id]));

        $this->expectException(UniqueConstraintViolationException::class);

        $this->linkHost($collection, CollectionHost::factory()->create(['custodian_id' => $custodian->id]));
    }

    public function test_a_host_can_serve_several_collections(): void
    {
        $custodian = Custodian::factory()->create();
        $host = CollectionHost::factory()->create(['custodian_id' => $custodian->id]);
        $first = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $second = Collection::factory()->create(['custodian_id' => $custodian->id]);

        $this->linkHost($first, $host);
        $this->linkHost($second, $host);

        $this->assertSame($host->id, $first->host->id);
        $this->assertSame($host->id, $second->host->id);
        $this->assertCount(2, $host->collections);
    }

    public function test_updating_a_collection_without_host_id_keeps_its_host(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $host = $this->linkHost($collection, CollectionHost::factory()->create(['custodian_id' => $custodian->id]));

        $this->actingAsJwt($this->user, [])
            ->putJson(self::BASE_URL.'/'.$collection->id, ['is_synthetic' => true])
            ->assertStatus(200)
            ->assertJsonPath('data.is_synthetic', true);

        $this->assertDatabaseHas('collection_host_has_collections', [
            'collection_id' => $collection->id,
            'collection_host_id' => $host->id,
        ]);
    }

    public function test_updating_a_collection_replaces_its_host(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $this->linkHost($collection, CollectionHost::factory()->create(['custodian_id' => $custodian->id]));
        $newHost = CollectionHost::factory()->create(['custodian_id' => $custodian->id]);

        $this->actingAsJwt($this->user, [])
            ->putJson(self::BASE_URL.'/'.$collection->id, ['host_id' => $newHost->id])
            ->assertStatus(200);

        $this->assertDatabaseCount('collection_host_has_collections', 1);
        $this->assertDatabaseHas('collection_host_has_collections', [
            'collection_id' => $collection->id,
            'collection_host_id' => $newHost->id,
        ]);
    }

    public function test_deleting_a_collection_soft_deletes_it_and_resets_state_to_draft(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $collection->setState(Collection::STATUS_ACTIVE);

        $this->actingAsJwt($this->user, [])
            ->deleteJson(self::BASE_URL.'/'.$collection->id)
            ->assertStatus(200);

        $this->assertSoftDeleted('collections', ['id' => $collection->id]);

        $trashed = Collection::withTrashed()->find($collection->id);
        $this->assertSame(Collection::STATUS_DRAFT, $trashed->getState());
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'collections',
            'event' => 'deleted',
            'subject_id' => $collection->id,
        ]);
    }

    public function test_deleted_collections_are_excluded_from_all_and_listed_under_deleted(): void
    {
        $custodian = Custodian::factory()->create();
        $kept = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $deleted = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $deleted->delete();

        foreach ([self::BASE_ADMIN_URL, self::BASE_ADMIN_URL.'?state=all'] as $url) {
            $response = $this->actingAsJwt($this->user, [])->getJson($url);
            $response->assertStatus(200);
            $this->assertSame([$kept->id], array_column($response->json('data.data'), 'id'));
        }

        $response = $this->actingAsJwt($this->user, [])
            ->getJson(self::BASE_ADMIN_URL.'?state=deleted');

        $response->assertStatus(200);
        $rows = $response->json('data.data');
        $this->assertSame([$deleted->id], array_column($rows, 'id'));
        $this->assertNotNull($rows[0]['deleted_at']);
    }

    public function test_deleted_collections_are_excluded_from_other_listings(): void
    {
        $custodian = Custodian::factory()->create();
        $deleted = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $deleted->setState(Collection::STATUS_ACTIVE);
        $deleted->delete();

        $this->actingAsJwt($this->user, [])
            ->getJson(self::BASE_URL.'/status/'.Collection::STATUS_ACTIVE)
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.data');

        $this->actingAsJwt($this->user, [])
            ->getJson(self::USER_COLLECTIONS_URL)
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function test_it_can_restore_a_deleted_collection_as_draft(): void
    {
        $custodian = Custodian::factory()->create();

        foreach ([
            Collection::STATUS_ACTIVE,
            Collection::STATUS_PENDING,
            Collection::STATUS_SUSPENDED,
            Collection::STATUS_REJECTED,
        ] as $state) {
            $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);
            $collection->setState($state);
            $collection->delete();

            $this->actingAsJwt($this->user, [])
                ->putJson(self::BASE_URL.'/'.$collection->id.'/restore')
                ->assertStatus(200);

            $restored = Collection::find($collection->id);
            $this->assertNotNull($restored);
            $this->assertSame(Collection::STATUS_DRAFT, $restored->getState());
            $this->assertDatabaseHas('activity_log', [
                'log_name' => 'collections',
                'event' => 'restored',
                'subject_id' => $collection->id,
            ]);
        }
    }

    public function test_it_cannot_restore_a_collection_that_is_not_deleted(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);

        $this->actingAsJwt($this->user, [])
            ->putJson(self::BASE_URL.'/'.$collection->id.'/restore')
            ->assertStatus(422);
    }

    public function test_it_cannot_restore_a_collection_without_access(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);
        $collection->delete();

        $nonAdmin = User::factory()->create();

        $this->actingAsJwt($nonAdmin, [])
            ->putJson(self::BASE_URL.'/'.$collection->id.'/restore')
            ->assertStatus(403);

        $this->assertSoftDeleted('collections', ['id' => $collection->id]);
    }

    public function test_it_returns_metadata_in_collection_details(): void
    {
        $custodian = Custodian::factory()->create();

        $collection = Collection::factory()->create([
            'custodian_id' => $custodian->id,
        ]);

        $this->attachMetadata($collection, [
            'os' => 'Linux',
            'biobank' => 'Demo Bank',
            'protocol' => 'Protocol Z',
        ]);

        $response = $this->actingAsJwt(
            $this->user,
            []
        )->getJson(self::BASE_URL.'/'.$collection->pid.'/details');

        $response->assertStatus(200);
        $response->assertJsonPath('data.latest_metadata.os', 'Linux');
        $response->assertJsonPath('data.latest_metadata.biobank', 'Demo Bank');
        $response->assertJsonPath('data.latest_metadata.protocol', 'Protocol Z');
    }

    public function test_details_ignore_a_newer_failed_concept_scan(): void
    {
        $collection = Collection::factory()->create(['custodian_id' => Custodian::factory()->create()->id]);

        $goodFileId = $this->createConceptScan($collection, status: 'done', conceptCount: 2, createdAt: now()->subHour());
        $this->createConceptScan($collection, status: 'failed', conceptCount: 0, createdAt: now());

        $response = $this->actingAsJwt($this->user, [])
            ->getJson(self::BASE_URL.'/'.$collection->pid.'/details');

        $response->assertStatus(200);
        $response->assertJsonPath('data.nconcepts', 2);
        $response->assertJsonPath('data.latest_successful_concept_result_file.id', $goodFileId);
        $response->assertJsonPath('data.latest_successful_concept_result_file.task.id', fn ($id) => $id !== null);
    }

    public function test_details_have_no_successful_concept_scan_when_every_scan_failed(): void
    {
        $collection = Collection::factory()->create(['custodian_id' => Custodian::factory()->create()->id]);

        $this->createConceptScan($collection, status: 'failed', conceptCount: 0, createdAt: now());

        $response = $this->actingAsJwt($this->user, [])
            ->getJson(self::BASE_URL.'/'.$collection->pid.'/details');

        $response->assertStatus(200);
        $response->assertJsonPath('data.nconcepts', 0);
        $response->assertJsonPath('data.latest_successful_concept_result_file', null);
    }

    private function createConceptScan(Collection $collection, string $status, int $conceptCount, Carbon $createdAt): int
    {
        $task = Task::factory()->create(['collection_id' => $collection->id]);

        $resultFileId = DB::table('result_files')->insertGetId([
            'pid' => (string) Str::uuid(),
            'task_id' => $task->id,
            'collection_id' => $collection->id,
            'path' => 'test/'.Str::uuid(),
            'file_name' => 'code.distribution',
            'status' => $status,
            'rows_processed' => $conceptCount,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        $rows = [];
        for ($i = 1; $i <= $conceptCount; $i++) {
            $rows[] = [
                'collection_id' => $collection->id,
                'task_id' => $task->id,
                'result_file_id' => $resultFileId,
                'concept_id' => 1000 + $i,
                'count' => 10,
                'name' => 'CONCEPT_'.$i,
                'category' => 'Condition',
                'description' => 'Concept '.$i,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ];
        }
        if ($rows !== []) {
            DB::table('distributions')->insert($rows);
        }

        return $resultFileId;
    }

    // public function test_it_can_list_collections_integrated_mode(): void
    // {
    //     Config::set('system.operation_mode', 'integrated');

    //     $fakeGatewayTeamId = 1111;
    //     $anotherFakeGatewayTeamId = 2222;
    //     $custodian = Custodian::factory()->create([
    //         'external_custodian_id' => $fakeGatewayTeamId
    //     ]);

    //     $anotherCustodian = Custodian::factory()->create([
    //         'external_custodian_id' => $anotherFakeGatewayTeamId
    //     ]);

    //     Collection::factory(5)->create([
    //         'custodian_id' => $custodian->id
    //     ]);
    //     Collection::factory(5)->create([
    //         'custodian_id' => $anotherCustodian->id
    //     ]);

    //     $overrides = [
    //         'user' => [
    //             'workgroups' => [[
    //                 'id' => 1,
    //                 'name' => 'cohort-admin'
    //             ]],
    //             'cohort_admin_teams' => [
    //                 [
    //                     'id' => $fakeGatewayTeamId,
    //                     'name' => $custodian->name
    //                 ]
    //             ]
    //         ]
    //     ];

    //     $response = $this->actingAsJwt(
    //         $this->user,
    //         $overrides
    //     )
    //         ->getJson(sprintf(self::CUSTODIAN_BASE_URL, $custodian->pid));
    //     // dd($response);

    //     $response->assertStatus(200);
    //     $this->assertEquals(5, count($response->json('data.data')));

    //     $response = $this->actingAsJwt(
    //         $this->user,
    //         $overrides
    //     )
    //         ->getJson(sprintf(self::CUSTODIAN_BASE_URL, $anotherCustodian->pid));

    //     $response->assertStatus(403);
    // }

    // public function test_the_application_can_group_by_custodian(): void
    // {
    //     $custodians = Custodian::factory()->count(2)->create();

    //     $collections = [
    //         [
    //             'name' => 'Collection One',
    //             'url' => fake()->url,
    //             'pid' => Str::uuid(),
    //             'type' => QueryContextType::Bunny,
    //             'custodian_id' => $custodians[0]->id,
    //             'status' => 1,
    //         ],
    //         [
    //             'name' => 'Collection Two',
    //             'url' => fake()->url,
    //             'pid' => Str::uuid(),
    //             'type' => QueryContextType::Bunny,
    //             'custodian_id' => $custodians[0]->id,
    //             'status' => 0,
    //         ],
    //         [
    //             'name' => 'Collection Three',
    //             'url' => fake()->url,
    //             'pid' => Str::uuid(),
    //             'type' => QueryContextType::Bunny,
    //             'custodian_id' => $custodians[0]->id,
    //             'status' => 1,
    //         ],
    //         [
    //             'name' => 'Collection Four',
    //             'url' => fake()->url,
    //             'pid' => Str::uuid(),
    //             'type' => QueryContextType::Bunny,
    //             'custodian_id' => $custodians[1]->id,
    //             'status' => 0,
    //         ],
    //     ];

    //     $response = $this->actingAsJwt(
    //         $this->user,
    //         []
    //     )
    //         ->getJson(self::BASE_URL . '?group_by=custodian.id');
    //     $response->assertStatus(200);

    //     $content = $response->json();

    //     $this->assertCount(2, $content['data']);
    //     $this->assertEqualsCanonicalizing(
    //         [3, 1],
    //         array_column($content['data'], 'total')
    //     );
    // }


    // public function test_it_lists_active_collections_for_user_by_workgroup_or_custodian(): void
    // {
    //     // $this->user->removeRole('admin');
    //     $user = $this->user;

    //     $custodianA = Custodian::factory()->create();
    //     $custodianB = Custodian::factory()->create();

    //     $user->custodians()->attach($custodianA->id);

    //     $wgAllowed = Workgroup::skip(3)->first(); // non-uk-industry
    //     $wgDenied = Workgroup::skip(4)->first(); // non-uk-research

    //     $user->workgroups()->attach($wgAllowed->id);

    //     $viaCustodian = $this->makeCollectionWithState(
    //         ['custodian_id' => $custodianA->id],
    //         Collection::STATUS_ACTIVE
    //     );

    //     $viaWorkgroup = $this->makeCollectionWithState(
    //         ['custodian_id' => $custodianB->id],
    //         Collection::STATUS_ACTIVE
    //     );
    //     $viaWorkgroup->workgroups()->attach($wgAllowed->id);

    //     $notVisible = $this->makeCollectionWithState(
    //         ['custodian_id' => $custodianB->id],
    //         Collection::STATUS_ACTIVE
    //     );
    //     $notVisible->workgroups()->attach($wgDenied->id);

    //     $response = $this->actingAsJwt(
    //         $this->user,
    //         []
    //     )->getJson(self::USER_COLLECTIONS_URL);

    //     $ids  = $this->idsFromOkResponse($response);

    //     $this->assertEqualsCanonicalizing(
    //         [$viaCustodian->id, $viaWorkgroup->id],
    //         $ids
    //     );
    // }

    public function test_it_only_returns_active_collections_for_user(): void
    {
        $this->user->removeRole('admin');
        $user = $this->user;

        $custodian = Custodian::factory()->create();
        $active = $this->makeCollectionWithState(
            ['custodian_id' => $custodian->id],
            Collection::STATUS_ACTIVE
        );
        $wg = Workgroup::first();

        UserHasWorkgroup::create(['user_id' => $user->id, 'workgroup_id' => $wg->id]);
        WorkgroupHasCollection::create(['collection_id' => $active->id, 'workgroup_id' => $wg->id]);

        $draft = $this->makeCollectionWithState(
            ['custodian_id' => $custodian->id],
            Collection::STATUS_DRAFT
        );

        $response = $this->actingAsJwt(
            $this->user,
            []
        )->getJson(self::USER_COLLECTIONS_URL);

        $response->assertStatus(200);

        $ids  = $this->idsFromOkResponse($response);

        $this->assertContains($active->id, $ids);
        $this->assertNotContains($draft->id, $ids);
    }

    public function test_it_returns_all_collections_for_custodian_user(): void
    {
        $this->user->removeRole('admin');

        $user = $this->user;

        $custodianA = Custodian::factory()->create();
        $custodianB = Custodian::factory()->create();

        $user->custodians()->attach($custodianA->id);

        $activeA = $this->makeCollectionWithState(
            ['custodian_id' => $custodianA->id],
            Collection::STATUS_ACTIVE
        );

        $draftA = $this->makeCollectionWithState(
            ['custodian_id' => $custodianA->id],
            Collection::STATUS_DRAFT
        );

        $activeB = $this->makeCollectionWithState(
            ['custodian_id' => $custodianB->id],
            Collection::STATUS_ACTIVE
        );

        $response = $this->actingAsJwt(
            $this->user,
            []
        )->getJson(self::USER_COLLECTIONS_URL);

        $response->assertStatus(200);

        $ids  = $this->idsFromOkResponse($response);
        $this->assertCount(2, $ids);
        $this->assertContains($activeA->id, $ids);
        $this->assertContains($draftA->id, $ids);
        $this->assertNotContains($activeB->id, $ids);
    }

    public function test_admin_gets_all_active_collections_regardless_of_workgroup_or_custodian(): void
    {
        $user =  $this->user;
        $user->assignRole('admin');

        $custodianA = Custodian::factory()->create();
        $custodianB = Custodian::factory()->create();

        $activeA = $this->makeCollectionWithState(
            ['custodian_id' => $custodianA->id],
            Collection::STATUS_ACTIVE
        );

        $activeB = $this->makeCollectionWithState(
            ['custodian_id' => $custodianB->id],
            Collection::STATUS_ACTIVE
        );

        $draftB = $this->makeCollectionWithState(
            ['custodian_id' => $custodianB->id],
            Collection::STATUS_DRAFT
        );

        $response = $response = $this->actingAsJwt(
            $this->user,
            []
        )->getJson(self::USER_COLLECTIONS_URL);

        $response->assertStatus(200);

        $ids  = $this->idsFromOkResponse($response);

        $this->assertContains($activeA->id, $ids);
        $this->assertContains($activeB->id, $ids);
        $this->assertContains($draftB->id, $ids);

        $user->removeRole('admin');
    }

    public function test_it_returns_last_ping_and_updates_activity_timestamp(): void
    {
        Carbon::setTestNow(now()->startOfSecond());

        $custodian = Custodian::factory()->create();

        $collection = Collection::factory()->create([
            'custodian_id' => $custodian->id,
        ]);

        $aLog = CollectionActivityLog::create([
            'collection_id' => $collection->id,
            'task_type' => TaskType::A->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $bLog = CollectionActivityLog::create([
            'collection_id' => $collection->id,
            'task_type' => TaskType::B->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAsJwt(
            $this->user,
            []
        )->getJson(self::BASE_URL.'/'.$collection->id);

        $response->assertStatus(200);
        $response->assertJsonPath('data.last_ping.a.id', $aLog->id);
        $response->assertJsonPath('data.last_ping.b.id', $bLog->id);

        $originalUpdatedAt = $aLog->updated_at->copy();

        Carbon::setTestNow($originalUpdatedAt->copy()->addMinute());

        app(CollectionPollRecorder::class)->record($collection, TaskType::A);

        $updatedALog = CollectionActivityLog::where([
            'collection_id' => $collection->id,
            'task_type' => TaskType::A->value,
        ])->first();

        $this->assertNotNull($updatedALog);
        $this->assertTrue($updatedALog->id === $aLog->id);
        $this->assertTrue($updatedALog->updated_at->gt($originalUpdatedAt));

        $response = $this->actingAsJwt(
            $this->user,
            []
        )->getJson(self::BASE_URL.'/'.$collection->id);

        $response->assertStatus(200);
        $response->assertJsonPath('data.last_ping.a.id', $aLog->id);
        $response->assertJsonPath(
            'data.last_ping.a.updated_at',
            $updatedALog->updated_at->toJSON()
        );
        $response->assertJsonPath('data.last_ping.b.id', $bLog->id);

        Carbon::setTestNow();
    }



    public function test_store_by_custodian_persists_location_death_and_specimen_flags(): void
    {
        $custodian = Custodian::factory()->create();
        $host = CollectionHost::factory()->create([
            'custodian_id' => $custodian->id,
        ]);

        $response = $this->actingAsJwt($this->user, [])
            ->postJson(sprintf(self::CUSTODIAN_BASE_URL, $custodian->pid), [
                'name' => 'Cohort With Death And Location',
                'description' => 'A collection that exposes both tables',
                'url' => 'https://example.org/collections/dp1026',
                'type' => QueryContextType::Bunny->value,
                'host_id' => $host->id,
                'location_enabled' => true,
                'death_enabled' => true,
                'specimen_enabled' => true,
            ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.location_enabled', true);
        $response->assertJsonPath('data.death_enabled', true);
        $response->assertJsonPath('data.specimen_enabled', true);

        $this->assertDatabaseHas('collections', [
            'id' => $response->json('data.id'),
            'location_enabled' => true,
            'death_enabled' => true,
            'specimen_enabled' => true,
        ]);
    }

    public function test_it_cannot_assign_a_deleted_host_to_a_collection(): void
    {
        $custodian = Custodian::factory()->create();
        $host = CollectionHost::factory()->create(['custodian_id' => $custodian->id]);
        $host->delete();

        $this->actingAsJwt($this->user, [])
            ->postJson(sprintf(self::CUSTODIAN_BASE_URL, $custodian->pid), [
                'name' => 'Cohort With Deleted Host',
                'description' => 'Should be rejected',
                'type' => QueryContextType::Bunny->value,
                'host_id' => $host->id,
            ])
            ->assertStatus(422);

        $collection = Collection::factory()->create(['custodian_id' => $custodian->id]);

        $this->actingAsJwt($this->user, [])
            ->putJson(self::BASE_URL.'/'.$collection->id, ['host_id' => $host->id])
            ->assertStatus(422);
    }

    public function test_store_by_custodian_defaults_location_death_and_specimen_flags_to_false(): void
    {
        $custodian = Custodian::factory()->create();
        $host = CollectionHost::factory()->create([
            'custodian_id' => $custodian->id,
        ]);

        $response = $this->actingAsJwt($this->user, [])
            ->postJson(sprintf(self::CUSTODIAN_BASE_URL, $custodian->pid), [
                'name' => 'Cohort Without Flags',
                'description' => 'A collection created without the new flags',
                'url' => 'https://example.org/collections/dp1026-default',
                'type' => QueryContextType::Bunny->value,
                'host_id' => $host->id,
            ]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('collections', [
            'id' => $response->json('data.id'),
            'location_enabled' => false,
            'death_enabled' => false,
            'specimen_enabled' => false,
        ]);
    }

    public function test_it_can_update_location_death_and_specimen_flags(): void
    {
        $custodian = Custodian::factory()->create();
        $host = CollectionHost::factory()->create([
            'custodian_id' => $custodian->id,
        ]);
        $collection = Collection::factory()->create([
            'custodian_id' => $custodian->id,
            'location_enabled' => false,
            'death_enabled' => false,
            'specimen_enabled' => false,
        ]);

        $response = $this->actingAsJwt($this->user, [])
            ->putJson(self::BASE_URL . '/' . $collection->id, [
                'host_id' => $host->id,
                'location_enabled' => true,
                'death_enabled' => true,
                'specimen_enabled' => true,
            ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.location_enabled', true);
        $response->assertJsonPath('data.death_enabled', true);
        $response->assertJsonPath('data.specimen_enabled', true);

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'location_enabled' => true,
            'death_enabled' => true,
            'specimen_enabled' => true,
        ]);
    }

    public function test_it_refuses_to_enable_tables_the_collections_bunny_version_cannot_answer(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create([
            'custodian_id' => $custodian->id,
            'location_enabled' => false,
            'death_enabled' => false,
            'specimen_enabled' => false,
        ]);
        CollectionMetadata::create(['collection_id' => $collection->id, 'bclink' => '1.7.0']);

        $response = $this->actingAsJwt($this->user, [])
            ->putJson(self::BASE_URL . '/' . $collection->id, [
                'location_enabled' => true,
                'death_enabled' => true,
                'specimen_enabled' => true,
            ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['location_enabled', 'death_enabled'], 'errors');
        $response->assertJsonMissingValidationErrors(['specimen_enabled'], 'errors');
        $this->assertStringContainsString('1.8.0', $response->json('errors.location_enabled.0'));

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'location_enabled' => false,
            'death_enabled' => false,
            'specimen_enabled' => false,
        ]);
    }

    public function test_it_still_saves_other_changes_when_a_flag_its_bunny_cannot_answer_is_already_on(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create([
            'custodian_id' => $custodian->id,
            'location_enabled' => true,
            'death_enabled' => true,
            'specimen_enabled' => true,
        ]);
        CollectionMetadata::create(['collection_id' => $collection->id, 'bclink' => '1.8.0']);

        $this->actingAsJwt($this->user, [])
            ->putJson(self::BASE_URL . '/' . $collection->id, [
                'name' => 'Renamed collection',
                'location_enabled' => true,
                'death_enabled' => true,
                'specimen_enabled' => true,
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'name' => 'Renamed collection',
            'death_enabled' => true,
        ]);
    }

    public function test_it_allows_enabling_tables_when_the_bunny_version_supports_them(): void
    {
        $custodian = Custodian::factory()->create();
        $collection = Collection::factory()->create([
            'custodian_id' => $custodian->id,
            'location_enabled' => false,
            'death_enabled' => false,
            'specimen_enabled' => false,
        ]);
        CollectionMetadata::create(['collection_id' => $collection->id, 'bclink' => '1.9.0']);

        $this->actingAsJwt($this->user, [])
            ->putJson(self::BASE_URL . '/' . $collection->id, [
                'location_enabled' => true,
                'death_enabled' => true,
                'specimen_enabled' => true,
            ])
            ->assertStatus(200);
    }

    public function test_non_owner_cannot_update_collection(): void
    {
        $custodian = Custodian::factory()->create();
        $host = CollectionHost::factory()->create([
            'custodian_id' => $custodian->id,
        ]);
        $collection = Collection::factory()->create([
            'custodian_id' => $custodian->id,
            'location_enabled' => false,
            'death_enabled' => false,
        ]);

        // A user who is neither an admin nor attached to the collection's custodian.
        $outsider = User::factory()->create();

        $response = $this->actingAsJwt($outsider, [])
            ->putJson(self::BASE_URL . '/' . $collection->id, [
                'host_id' => $host->id,
                'location_enabled' => true,
                'death_enabled' => true,
            ]);

        $response->assertStatus(403);

        // The collection must be unchanged.
        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'location_enabled' => false,
            'death_enabled' => false,
        ]);
    }

    private function makeATask(Collection $collection, int $attempts, Carbon $at, bool $failed = false): Task
    {
        return Task::factory()->create([
            'collection_id' => $collection->id,
            'task_type' => TaskType::A,
            'attempts' => $attempts,
            'created_at' => $at,
            'completed_at' => $at,
            'failed_at' => $failed ? $at : null,
        ]);
    }

    private function makeResult(Task $task, string $status): void
    {
        $result = new Result(['task_id' => $task->id, 'count' => 0, 'status' => $status]);
        $result->pid = (string) Str::uuid();
        $result->save();
    }

    private function makeCollectionWithState(array $attrs, string $state): Collection
    {
        $collection = Collection::factory()->create($attrs);
        $collection->setState($state);

        return $collection->fresh();
    }

    private function attachMetadata(Collection $collection, array $overrides = []): void
    {
        $collection->latestMetadata()->create(array_merge([
            'os' => 'Linux',
            'bclink' => 'BC123',
            'biobank' => 'Test Biobank',
            'datamodel' => 'OMOP',
            'protocol' => 'Protocol A',
            'rounding' => '2dp',
            'threshold' => '5',
        ], $overrides));
    }

    private function linkHost(Collection $collection, CollectionHost $host): CollectionHost
    {
        CollectionHostHasCollection::create([
            'collection_host_id' => $host->id,
            'collection_id' => $collection->id,
        ]);

        return $host;
    }

}
