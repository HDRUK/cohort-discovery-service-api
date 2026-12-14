<?php

namespace Tests\Feature\Api\V1;

use App\Enums\TaskType;
use App\Models\Collection;
use App\Models\Query;
use App\Models\Task;
use App\Models\User;
use DB;
use Str;
use Tests\TestCase;
use Tests\Traits\GrantsCollectionAccess;

class QueryControllerTest extends TestCase
{
    use GrantsCollectionAccess;

    private const BASE_URL = '/api/v1/queries';

    private const QUERY_URL = '/api/v1/query';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement('SET FOREIGN_KEY_CHECKS=0;');
        User::truncate();
        Task::truncate();
        Query::truncate();
        Collection::truncate();
        DB::statement('SET FOREIGN_KEY_CHECKS=1;');
        $this->resetCollectionAccess();

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->enableObservers();

        $this->user = User::factory()->create();
        $this->user->assignRole('admin');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_can_search_queries(): void
    {
        $this->enableMiddleware();
        $this->disableObservers();

        $collections = Collection::factory()->bunny()->count(3)->create();

        $payload = [
            'name' => 'Test Query',
            'definition' => ['some' => 'definition'],
            'collection_filter' => $collections->pluck('pid')->toArray(),
            'task_type' => TaskType::A,
        ];

        $response = $this->actingAsJwt($this->user)
            ->postJson(self::BASE_URL, $payload);

        $response->assertCreated()
            ->assertJsonStructure([
                'data' => [
                    'query_pid',
                    'task_count',
                    'task_pids',
                ],
            ]);

        $this->assertDatabaseHas(Query::class, ['name' => 'Test Query']);

        $response = $this->getJson(self::BASE_URL.'?name[]=Test%20Query');
        $response->assertStatus(200);

        $content = $response->json('data');

        $this->assertTrue(count($content['data']) === 1);
        $this->assertTrue($content['data'][0]['name'] === $payload['name']);

        foreach ($content['data'][0]['tasks'] as $t) {
            $this->assertEquals($t['query_id'], $content['data'][0]['id']);
        }
    }

    /**
     * Creates a query owned by the test user with one availability task,
     * so it is listed by GET /queries.
     */
    private function createListedQuery(string $name, array $definition): Query
    {
        $query = Query::factory()->create([
            'user_id' => $this->user->id,
            'name' => $name,
            'definition' => $definition,
        ]);

        Task::factory()->create([
            'query_id' => $query->id,
            'task_type' => TaskType::A,
        ]);

        return $query;
    }

    private function conceptRule(int $conceptId, string $conceptName, string $category): array
    {
        return [
            'id' => (string) Str::uuid(),
            'field' => strtolower($category),
            'operator' => '=',
            'concept' => [
                'concept_id' => $conceptId,
                'name' => $conceptName,
                'category' => $category,
            ],
        ];
    }

    private function searchQueryNames(string $term): array
    {
        $response = $this->actingAsJwt($this->user)
            ->getJson(self::BASE_URL.'?search_term='.rawurlencode($term));

        $response->assertOk();

        return collect($response->json('data.data'))->pluck('name')->sort()->values()->all();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function search_term_matches_concept_names_ignoring_case(): void
    {
        // Query names are often just a UUID, so users need to find queries by
        // the concepts shown in the translated query text instead.
        $this->enableMiddleware();
        $this->disableObservers();

        $this->createListedQuery('diabetes-query', [
            'combinator' => 'and',
            'rules' => [$this->conceptRule(201826, 'Type 2 diabetes mellitus', 'Condition')],
        ]);
        $this->createListedQuery('hypertension-query', [
            'combinator' => 'and',
            'rules' => [$this->conceptRule(320128, 'Hypertensive disorder', 'Condition')],
        ]);

        $this->assertSame(['diabetes-query'], $this->searchQueryNames('type 2 DIABETES'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function search_term_matches_concepts_in_nested_rule_groups(): void
    {
        $this->enableMiddleware();
        $this->disableObservers();

        $this->createListedQuery('nested-query', [
            'combinator' => 'and',
            'rules' => [
                [
                    'combinator' => 'or',
                    'rules' => [$this->conceptRule(4001730, 'Venous blood specimen', 'Specimen')],
                ],
            ],
        ]);
        $this->createListedQuery('urine-query', [
            'combinator' => 'and',
            'rules' => [$this->conceptRule(4000637, 'Urine specimen', 'Specimen')],
        ]);

        $this->assertSame(['nested-query'], $this->searchQueryNames('venous blood'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function search_term_does_not_match_definition_json_keys_or_other_values(): void
    {
        // A plain LIKE over the JSON would match key names ("category") and
        // non-name values ("Condition"), returning almost every query.
        $this->enableMiddleware();
        $this->disableObservers();

        $this->createListedQuery('diabetes-query', [
            'combinator' => 'and',
            'rules' => [$this->conceptRule(201826, 'Type 2 diabetes mellitus', 'Condition')],
        ]);

        $this->assertSame([], $this->searchQueryNames('category'));
        $this->assertSame([], $this->searchQueryNames('Condition'));
        $this->assertSame([], $this->searchQueryNames('201826'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function search_term_still_matches_the_query_name(): void
    {
        $this->enableMiddleware();
        $this->disableObservers();

        $this->createListedQuery('My diabetes cohort', [
            'combinator' => 'and',
            'rules' => [$this->conceptRule(320128, 'Hypertensive disorder', 'Condition')],
        ]);
        $this->createListedQuery('Unrelated', [
            'combinator' => 'and',
            'rules' => [$this->conceptRule(320128, 'Hypertensive disorder', 'Condition')],
        ]);

        $this->assertSame(['My diabetes cohort'], $this->searchQueryNames('diabetes'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function search_term_only_returns_the_users_own_queries(): void
    {
        // The search ORs name and concept matches. If that OR were not kept in
        // its own group, the name branch would escape the user_id condition
        // and list other users' queries, so their query matches by name too.
        $this->enableMiddleware();
        $this->disableObservers();

        $this->createListedQuery('mine', [
            'combinator' => 'and',
            'rules' => [$this->conceptRule(201826, 'Type 2 diabetes mellitus', 'Condition')],
        ]);

        $otherUser = User::factory()->create();
        $theirs = Query::factory()->create([
            'user_id' => $otherUser->id,
            'name' => 'their diabetes query',
            'definition' => [
                'combinator' => 'and',
                'rules' => [$this->conceptRule(201826, 'Type 2 diabetes mellitus', 'Condition')],
            ],
        ]);
        Task::factory()->create(['query_id' => $theirs->id, 'task_type' => TaskType::A]);

        $this->assertSame(['mine'], $this->searchQueryNames('diabetes'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function search_term_longer_than_255_characters_is_rejected(): void
    {
        $this->enableMiddleware();

        $this->actingAsJwt($this->user)
            ->getJson(self::BASE_URL.'?search_term='.str_repeat('a', 256))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['search_term']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_validates_input_when_submitting_query(): void
    {
        $response = $this->postJson(self::BASE_URL, []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['definition','task_type']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_creates_query_and_tasks_correctly(): void
    {
        $this->disableObservers();
        $this->enableMiddleware();

        $n = 3;
        $collections = Collection::factory()->bunny()->count($n)->create();

        $payload = [
            'name' => 'Test Query',
            'definition' => ['some' => 'definition'],
            'collection_filter' => $collections->pluck('pid')->toArray(),
            'task_type' => TaskType::A,
        ];

        $response = $this->actingAsJwt($this->user)
            ->postJson(self::BASE_URL, $payload);

        $content = $response->json('data');

        $queryPid = $content['query_pid'];
        $this->assertNotNull($queryPid);

        $response->assertCreated()
            ->assertJsonStructure([
                'data' => [
                    'query_pid',
                    'task_count',
                    'task_pids',
                ],
            ]);

        $this->assertDatabaseCount(Task::class, $n);
        $this->assertDatabaseHas(Query::class, ['name' => 'Test Query']);

        $q = Query::where('pid', $queryPid)->first();
        $this->assertNotNull($q->created_at);
        $this->assertNotNull($q->updated_at);

        $this->enableObservers();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_only_creates_tasks_for_filtered_collections(): void
    {
        $this->disableObservers();
        $this->enableMiddleware();

        $included = Collection::factory()->bunny()->create();
        Collection::factory()->bunny()->count(2)->create();

        $payload = [
            'name' => 'Filtered Query',
            'definition' => ['some' => 'definition'],
            'collection_filter' => [$included->pid],
            'task_type' => 'a',
        ];

        $response = $this->actingAsJwt($this->user)
            ->postJson(self::BASE_URL, $payload);

        $response->assertCreated()
            ->assertJsonPath('data.task_count', 1)
            ->assertJsonCount(1, 'data.task_pids');

        $this->assertDatabaseCount(Task::class, 1);
        $this->assertDatabaseHas(Query::class, ['name' => 'Filtered Query']);

        $this->enableObservers();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_creates_and_views_with_correct_auth(): void
    {
        $this->disableObservers();
        $this->enableMiddleware();

        $altUser = User::factory()->create();

        $n = 3;
        $collections = Collection::factory()->bunny()->count($n)->create();

        $payload = [
            'name' => 'Test Query',
            'definition' => ['some' => 'definition'],
            'collection_filter' => $collections->pluck('pid')->toArray(),
            'task_type' => TaskType::A->value,
        ];

        $response = $this->actingAsJwt($this->user)
            ->postJson(self::BASE_URL, $payload);

        $response->assertCreated();

        $pid = $response->decodeResponseJson()['data']['query_pid'];

        $response = $this->actingAsJwt($this->user)
            ->get(self::QUERY_URL.'/'.$pid);

        $response->assertSuccessful();

        $response = $this->actingAsJwt($altUser)
            ->get(self::QUERY_URL.'/'.$pid);
        $response->assertForbidden();

        $response = $this->actingAsJwt($this->user)
            ->get(self::BASE_URL);
        $response->assertSuccessful();

        $this->assertEquals(1, count($response->json('data.data')));

        $response = $this->actingAsJwt($altUser)
            ->get(self::BASE_URL);
        $response->assertSuccessful();

        $this->assertEquals(0, count($response->json('data.data')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_can_duplicate_and_rerun_a_query(): void
    {
        $this->disableObservers();
        $this->enableMiddleware();

        $collections = Collection::factory()->bunny()->count(3)->create();

        $payload = [
            'name' => 'Test Query 123',
            'definition' => ['some' => 'definition'],
            'collection_filter' => $collections->pluck('pid')->toArray(),
            'task_type' => TaskType::A,
        ];

        $response = $this->actingAsJwt($this->user)
            ->postJson(self::BASE_URL, $payload);

        $response->assertCreated();

        $pid = $response->decodeResponseJson()['data']['query_pid'];

        // Now duplicate and re-run
        $response = $this->actingAsJwt($this->user)
            ->getJson(self::QUERY_URL.'/re-run/'.$pid);

        $response->assertStatus(200);

        $content = $response->json('data');

        $query = Query::where('pid', $content['query_pid'])->first();
        $tasks = Task::where('query_id', $query->id)->get();

        $this->assertTrue(Str::contains($query->name, 'ReRun'));
        $this->assertTrue($query->pid === $content['query_pid']);
        $this->assertTrue(count($tasks) === 3);

        foreach ($tasks as $t) {
            $this->assertEquals($t->query_id, $query->id);
            $this->assertEquals($t->completed_at, null);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_forbids_submitting_to_a_collection_the_user_cannot_see(): void
    {
        $this->disableObservers();
        $this->enableMiddleware();

        $user = User::factory()->create();
        $user->assignRole('user');
        $collection = Collection::factory()->bunny()->create();

        $this->actingAsJwt($user)
            ->postJson(self::BASE_URL, [
                'name' => 'Hidden collection query',
                'definition' => ['some' => 'definition'],
                'collection_filter' => [$collection->pid],
                'task_type' => TaskType::A,
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('queries', 0);
        $this->assertDatabaseCount('tasks', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_forbids_rerunning_a_query_once_its_collection_is_no_longer_visible(): void
    {
        $this->disableObservers();
        $this->enableMiddleware();

        $user = User::factory()->create();
        $user->assignRole('user');
        $collection = Collection::factory()->bunny()->create();
        $this->grantCollectionAccess($user, $collection);

        $pid = $this->actingAsJwt($user)
            ->postJson(self::BASE_URL, [
                'name' => 'Visible collection query',
                'definition' => ['some' => 'definition'],
                'collection_filter' => [$collection->pid],
                'task_type' => TaskType::A,
            ])
            ->assertCreated()
            ->json('data.query_pid');

        $user->workgroups()->detach();

        $this->actingAsJwt($user)
            ->getJson(self::QUERY_URL.'/re-run/'.$pid)
            ->assertForbidden();

        $this->assertDatabaseCount('queries', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_forbids_rerunning_another_users_query(): void
    {
        $this->disableObservers();
        $this->enableMiddleware();

        $owner = User::factory()->create();
        $owner->assignRole('user');
        $other = User::factory()->create();
        $other->assignRole('user');
        $collection = Collection::factory()->bunny()->create();
        $this->grantCollectionAccess($owner, $collection);
        $this->grantCollectionAccess($other, $collection);

        $query = Query::factory()->create(['user_id' => $owner->id]);
        Task::factory()->create(['query_id' => $query->id, 'collection_id' => $collection->id]);

        $this->actingAsJwt($other)
            ->getJson(self::QUERY_URL.'/re-run/'.$query->pid)
            ->assertForbidden();

        $this->assertDatabaseCount('queries', 1);
        $this->assertDatabaseCount('tasks', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_returns_not_found_when_rerunning_an_unknown_query(): void
    {
        $this->disableObservers();
        $this->enableMiddleware();

        $this->actingAsJwt($this->user)
            ->getJson(self::QUERY_URL.'/re-run/'.Str::uuid())
            ->assertNotFound();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_can_delete_a_single_query(): void
    {
        $this->disableObservers();
        $this->enableMiddleware();

        $collections = Collection::factory()->bunny()->count(3)->create();

        $payload = [
            'name' => 'Test Query 123',
            'definition' => ['some' => 'definition'],
            'collection_filter' => $collections->pluck('pid')->toArray(),
            'task_type' => TaskType::A,
        ];

        $response = $this->actingAsJwt($this->user)
            ->postJson(self::BASE_URL, $payload);

        $response->assertCreated();

        $pid = $response->decodeResponseJson()['data']['query_pid'];

        // Now delete the query
        $response = $this->actingAsJwt($this->user)
            ->deleteJson(self::QUERY_URL.'/'.$pid);

        $response->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_can_delete_queries_in_bulk(): void
    {
        $this->disableObservers();
        $this->enableMiddleware();

        $pids = [];

        $collections = Collection::factory()->bunny()->count(3)->create();

        $payload = [
            'name' => 'Test Query 123',
            'definition' => ['some' => 'definition'],
            'collection_filter' => $collections->pluck('pid')->toArray(),
            'task_type' => TaskType::A,
        ];

        $response = $this->actingAsJwt($this->user)
            ->postJson(self::BASE_URL, $payload);

        $response->assertCreated();

        $pids[] = $response->decodeResponseJson()['data']['query_pid'];

        $payload = [
            'name' => 'Test Query 123456',
            'definition' => ['some' => 'definition'],
            'collection_filter' => $collections->pluck('pid')->toArray(),
            'task_type' => TaskType::A,
        ];

        $response = $this->actingAsJwt($this->user)
            ->postJson(self::BASE_URL, $payload);

        $response->assertCreated();

        $pids[] = $response->decodeResponseJson()['data']['query_pid'];

        // Now delete the queries in bulk
        $response = $this->actingAsJwt($this->user)
            ->postJson(self::BASE_URL . '/delete/bulk', [
                'keys' => $pids,
            ]);

        $response->assertStatus(200);

        $queries = Query::whereIn('pid', $pids)->get();
        foreach ($queries as $query) {
            $this->assertTrue($query->deleted_at !== null);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_can_translate_a_query_definition_into_bunny_format_without_submitting(): void
    {
        $this->enableMiddleware();
        $this->disableObservers();

        $definition = [
            'id' => 'a3f696208-11a8-4daf-86be-ce158b53606c',
            'rules' => [
                [
                    'id' => '3f696208-11a8-4daf-86be-ce158b53606c',
                    'exclude' => false,
                    'rule' => [
                        'concept' => [
                            'concept_id' => 3955320,
                            'description' => 'Moderna - SARS-CoV-2 (COVID-19) vaccine',
                            'category' => 'Drug',
                            'children' => [],
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->actingAsJwt($this->user)
            ->postJson(self::BASE_URL.'/translate/bunny', [
                'definition' => $definition,
            ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'groups_oper',
                    'groups',
                ],
            ]);

        $this->assertDatabaseCount(Query::class, 0);
        $this->assertDatabaseCount(Task::class, 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_rejects_bunny_translation_without_a_definition(): void
    {
        $this->enableMiddleware();
        $this->disableObservers();

        $response = $this->actingAsJwt($this->user)
            ->postJson(self::BASE_URL.'/translate/bunny', []);

        $response->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_rejects_translation_for_an_unsupported_context(): void
    {
        $this->enableMiddleware();
        $this->disableObservers();

        $response = $this->actingAsJwt($this->user)
            ->postJson(self::BASE_URL.'/translate/not-a-real-context', [
                'definition' => ['id' => 'root', 'rules' => []],
            ]);

        $response->assertStatus(422)
            ->assertJsonStructure(['errors' => ['context']]);
    }
}
