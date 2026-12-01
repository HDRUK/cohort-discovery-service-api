<?php

namespace Tests\Feature;

use App\Enums\ClaimTrust;
use App\Models\Custodian;
use App\Models\User;
use App\Support\ApplicationMode;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class DecodeJwtIntegratedTest extends TestCase
{
    private string $url = '/api/v1/user';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('system.operation_mode', ApplicationMode::INTEGRATED);
        Config::set('integrated.jwt_secret', Config::get('api.jwt_secret', 'test_secret'));
        Config::set('claimsaccesscontrol.sync.custodians.trust', ClaimTrust::ALWAYS->value);
        Config::set('claimsaccesscontrol.sync.custodians.authoritative', true);

        $this->enableMiddleware();
        $this->user = User::factory()->create(['external_id' => (string) random_int(100000, 999999999)]);
    }

    public function test_gateway_teams_with_integer_ids_are_synced_as_custodians(): void
    {
        $response = $this->actingAsJwt($this->user, [
            'user' => [
                'id' => $this->user->external_id,
                'cohort_admin_teams' => [
                    ['id' => 21, 'name' => 'Acme Trust'],
                    ['id' => 22, 'name' => 'Beta Trust'],
                ],
            ],
        ])->getJson($this->url);

        $response->assertOk();
        $this->assertSame(
            ['21', '22'],
            Custodian::whereIn('name', ['Acme Trust', 'Beta Trust'])->orderBy('external_custodian_id')->pluck('external_custodian_id')->all()
        );
        $this->assertEqualsCanonicalizing(
            ['Acme Trust', 'Beta Trust'],
            $this->user->custodians()->pluck('name')->all()
        );
    }

    public function test_user_whose_external_email_changed_is_found_by_external_id(): void
    {
        $externalId = random_int(100000, 999999999);
        $newEmail = fake()->unique()->safeEmail();
        $user = User::factory()->create(['external_id' => (string) $externalId]);
        $storedEmail = $user->email;

        $this->actingAsJwt($newEmail, ['user' => ['id' => $externalId]])
            ->getJson($this->url)
            ->assertOk();

        $this->assertSame($storedEmail, $user->fresh()->email);
    }

    public function test_email_belonging_to_another_external_user_is_not_rebound(): void
    {
        $ownerExternalId = (string) random_int(100000, 999999999);
        $owner = User::factory()->create(['external_id' => $ownerExternalId]);

        $this->actingAsJwt($owner->email, ['user' => ['id' => (int) $ownerExternalId + 1]])
            ->getJson($this->url)
            ->assertNotFound();

        $this->assertSame($ownerExternalId, $owner->fresh()->external_id);
    }

    public function test_row_without_an_external_id_is_not_linked_by_email(): void
    {
        $unlinked = User::factory()->create(['external_id' => null]);

        $this->actingAsJwt($unlinked->email, ['user' => ['id' => random_int(100000, 999999999)]])
            ->getJson($this->url)
            ->assertNotFound();

        $this->assertNull($unlinked->fresh()->external_id);
    }

    public function test_token_without_an_external_user_id_is_rejected(): void
    {
        $this->actingAsJwt($this->user)
            ->getJson($this->url)
            ->assertUnauthorized();
    }
}
