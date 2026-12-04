<?php

namespace Tests\Feature;

use App\Enums\OmopVocabularyVersionSource;
use App\Enums\OmopVocabularyVersionStatus;
use App\Jobs\ActivateVocabularyVersion;
use App\Models\OmopVocabularyVersion;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;
use Tests\TestCase;

class OmopVocabularyVersionEndpointsTest extends TestCase
{
    private const BASE_URL = '/api/v1/admin/omop/vocabulary-versions';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableMiddleware();
        DB::table('omop_vocabulary_versions')->delete();
        Feature::activate('admin-omop-vocabulary');

        $this->admin = User::factory()->create(['name' => 'Example Admin']);
        $this->admin->assignRole('admin');
    }

    public function test_admins_cannot_reach_the_endpoints_while_the_feature_is_off(): void
    {
        Feature::deactivate('admin-omop-vocabulary');
        $version = $this->makeVersion(OmopVocabularyVersionStatus::READY);

        $this->actingAsJwt($this->admin)->getJson(self::BASE_URL)->assertBadRequest();
        $this->actingAsJwt($this->admin)->getJson('/api/v1/admin/omop/vocabulary-status')->assertBadRequest();
        $this->actingAsJwt($this->admin)->postJson(self::BASE_URL."/{$version->id}/activate")->assertBadRequest();
        $this->assertSame(OmopVocabularyVersionStatus::READY, $version->refresh()->status);
    }

    public function test_non_admins_are_forbidden_from_every_endpoint(): void
    {
        $version = $this->makeVersion(OmopVocabularyVersionStatus::READY);
        $user = User::factory()->create();

        $this->actingAsJwt($user)->getJson(self::BASE_URL)->assertForbidden();
        $this->actingAsJwt($user)->getJson(self::BASE_URL."/{$version->id}")->assertForbidden();
        $this->actingAsJwt($user)->getJson(self::BASE_URL."/{$version->id}/progress")->assertForbidden();
        $this->actingAsJwt($user)->postJson(self::BASE_URL."/{$version->id}/activate")->assertForbidden();
    }

    public function test_non_admins_cannot_probe_for_unknown_versions(): void
    {
        $user = User::factory()->create();

        $this->actingAsJwt($user)->getJson(self::BASE_URL.'/999999')->assertForbidden();
        $this->actingAsJwt($user)->postJson(self::BASE_URL.'/999999/activate')->assertForbidden();
    }

    public function test_index_lists_versions_newest_first_with_pagination(): void
    {
        $baseline = $this->makeVersion(OmopVocabularyVersionStatus::ACTIVE, [
            'label' => 'Baseline',
            'source' => OmopVocabularyVersionSource::BASELINE,
            'activated_at' => now(),
        ]);
        $candidate = $this->makeVersion(OmopVocabularyVersionStatus::READY, [
            'label' => 'Athena v20260227',
            'created_by' => $this->admin->id,
        ]);

        $response = $this->actingAsJwt($this->admin)->getJson(self::BASE_URL.'?per_page=1');

        $response->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.per_page', 1)
            ->assertJsonPath('data.data.0.id', $candidate->id)
            ->assertJsonPath('data.data.0.label', 'Athena v20260227')
            ->assertJsonPath('data.data.0.status', 'ready')
            ->assertJsonPath('data.data.0.source', 'cli')
            ->assertJsonPath('data.data.0.is_active', false)
            ->assertJsonPath('data.data.0.created_by.name', 'Example Admin');

        $this->actingAsJwt($this->admin)->getJson(self::BASE_URL.'?page=2&per_page=1')
            ->assertJsonPath('data.data.0.id', $baseline->id)
            ->assertJsonPath('data.data.0.is_active', true)
            ->assertJsonPath('data.data.0.created_by', null);
    }

    public function test_show_returns_the_version_in_the_documented_shape(): void
    {
        $version = $this->makeVersion(OmopVocabularyVersionStatus::READY, [
            'athena_release' => 'v5.0 27-FEB-26',
            'row_counts' => ['concept' => 7106700],
            'warnings' => [['code' => 'schema_mismatch', 'details' => ['concept: primary key expected (concept_id), found none']]],
        ]);

        $this->actingAsJwt($this->admin)->getJson(self::BASE_URL."/{$version->id}")
            ->assertOk()
            ->assertJsonPath('data.athena_release', 'v5.0 27-FEB-26')
            ->assertJsonPath('data.row_counts.concept', 7106700)
            ->assertJsonPath('data.warnings.0.code', 'schema_mismatch')
            ->assertJsonStructure(['data' => [
                'id', 'label', 'status', 'mode', 'source', 'is_active', 'cdm_version', 'athena_release',
                'database_name', 'base_version', 'rerun_of_version_id', 'options', 'load_method', 'files',
                'row_counts', 'delta_summary', 'impact_summary', 'warnings', 'error', 'created_by',
                'activated_by', 'created_at', 'activated_at', 'deactivated_at',
            ]]);
    }

    public function test_show_returns_404_for_an_unknown_version(): void
    {
        $this->actingAsJwt($this->admin)->getJson(self::BASE_URL.'/999999')->assertNotFound();
    }

    public function test_progress_reports_status_and_error(): void
    {
        $version = $this->makeVersion(OmopVocabularyVersionStatus::ACTIVATING);

        $this->actingAsJwt($this->admin)->getJson(self::BASE_URL."/{$version->id}/progress")
            ->assertOk()
            ->assertJsonPath('data.status', 'activating')
            ->assertJsonPath('data.phase', 'activating')
            ->assertJsonPath('data.error', null);
    }

    public function test_activate_queues_the_activation_for_the_requesting_admin(): void
    {
        Bus::fake();
        $version = $this->makeVersion(OmopVocabularyVersionStatus::READY, ['error' => 'A previous attempt failed.']);

        $this->actingAsJwt($this->admin)->postJson(self::BASE_URL."/{$version->id}/activate")
            ->assertStatus(202)
            ->assertJsonPath('data.id', $version->id)
            ->assertJsonPath('data.error', null);

        Bus::assertDispatched(
            ActivateVocabularyVersion::class,
            fn (ActivateVocabularyVersion $job) => $job->versionId === $version->id && $job->activatedBy === $this->admin->id
        );
    }

    public function test_activate_rolls_back_to_an_archived_version(): void
    {
        Bus::fake();
        $archived = $this->makeVersion(OmopVocabularyVersionStatus::ARCHIVED);

        $this->actingAsJwt($this->admin)->postJson(self::BASE_URL."/{$archived->id}/activate")->assertStatus(202);

        Bus::assertDispatched(ActivateVocabularyVersion::class);
    }

    public function test_activate_refuses_the_active_version(): void
    {
        Bus::fake();
        $active = $this->makeVersion(OmopVocabularyVersionStatus::ACTIVE);

        $this->actingAsJwt($this->admin)->postJson(self::BASE_URL."/{$active->id}/activate")
            ->assertStatus(409)
            ->assertJsonPath('data.code', 'already_active');

        Bus::assertNotDispatched(ActivateVocabularyVersion::class);
    }

    public function test_activate_refuses_while_another_activation_is_running(): void
    {
        Bus::fake();
        $this->makeVersion(OmopVocabularyVersionStatus::ACTIVATING);
        $candidate = $this->makeVersion(OmopVocabularyVersionStatus::READY);

        $this->actingAsJwt($this->admin)->postJson(self::BASE_URL."/{$candidate->id}/activate")
            ->assertStatus(409)
            ->assertJsonPath('data.code', 'activation_in_progress');

        Bus::assertNotDispatched(ActivateVocabularyVersion::class);
    }

    private function makeVersion(OmopVocabularyVersionStatus $status, array $attributes = []): OmopVocabularyVersion
    {
        return OmopVocabularyVersion::create(array_merge([
            'label' => 'Version',
            'source' => OmopVocabularyVersionSource::CLI,
            'status' => $status,
            'cdm_version' => '5.4',
            'database_name' => 'omop_test_cdm54_v1',
        ], $attributes));
    }
}
