<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Authentication\IntegratedAuthenticationService;
use App\Support\ApplicationMode;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class IntegratedAuthenticationServiceTest extends TestCase
{
    private int $externalId;

    private int $otherExternalId;

    private string $legacyEmail;

    private string $placeholderEmail;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('system.operation_mode', ApplicationMode::INTEGRATED);
        Config::set('integrated.jwt_secret', Config::get('api.jwt_secret', 'test_secret'));
        Config::set('integrated.api_uri', 'https://external.test/api/v1/');
        Config::set('integrated.auth_uri', 'https://external.test/oauth/token');

        $this->externalId = random_int(100000, 999999999);
        $this->otherExternalId = $this->externalId + 1;
        $hash = Str::lower(Str::random(12));
        $this->legacyEmail = "{$hash}member@example.org";
        $this->placeholderEmail = "{$hash}.member@example.org.invalid";
    }

    public function test_user_whose_external_email_changed_keeps_their_local_account(): void
    {
        $existing = $this->existingUser();
        $usersBefore = User::count();

        $user = $this->authenticate($this->fakeExternalApi($this->placeholderEmail));

        $this->assertTrue($user->is($existing));
        $this->assertSame($this->placeholderEmail, $existing->fresh()->email);
        $this->assertSame($usersBefore, User::count());
    }

    public function test_finalise_succeeds_after_external_email_change(): void
    {
        $this->existingUser();
        $this->fakeExternalApi($this->placeholderEmail);

        $this->finalise()
            ->assertOk()
            ->assertJsonStructure(['redirect_url']);
    }

    public function test_finalise_refuses_an_email_that_belongs_to_another_external_user(): void
    {
        $owner = User::factory()->create([
            'email' => $this->legacyEmail,
            'external_id' => (string) $this->otherExternalId,
        ]);
        $usersBefore = User::count();
        $this->fakeExternalApi($this->legacyEmail);

        $this->finalise()->assertForbidden();

        $this->assertSame((string) $this->otherExternalId, $owner->fresh()->external_id);
        $this->assertSame($usersBefore, User::count());
    }

    public function test_finalise_refuses_a_token_with_an_empty_user_id_before_calling_the_external_api(): void
    {
        $this->fakeExternalApi($this->legacyEmail, ['id' => '']);

        $this->finalise()->assertForbidden();

        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), '/users/'));
    }

    public function test_refused_login_is_logged_with_ids_only(): void
    {
        $owner = User::factory()->create([
            'email' => $this->legacyEmail,
            'external_id' => (string) $this->otherExternalId,
        ]);
        $this->fakeExternalApi($this->legacyEmail);
        Log::spy();

        $this->finalise()->assertForbidden();

        Log::shouldHaveReceived('warning')->withArgs(
            fn ($message) => str_contains($message, (string) $owner->id) && ! str_contains($message, $this->legacyEmail)
        );
        Log::shouldNotHaveReceived('error');
    }

    public function test_unchanged_email_returns_the_same_user_without_saving(): void
    {
        $existing = $this->existingUser();
        $existing->forceFill(['name' => 'Jane Doe'])->saveQuietly();
        $updatedAt = $existing->fresh()->updated_at;
        $this->travel(5)->minutes();

        $user = $this->authenticate($this->fakeExternalApi($this->legacyEmail));

        $this->assertTrue($user->is($existing));
        $this->assertEquals($updatedAt, $existing->fresh()->updated_at);
    }

    public function test_unknown_external_user_is_created_with_their_external_id(): void
    {
        $user = $this->authenticate($this->fakeExternalApi($this->placeholderEmail));

        $this->assertSame($this->placeholderEmail, $user->email);
        $this->assertSame((string) $this->externalId, $user->external_id);
    }

    public function test_finalise_refuses_to_link_a_row_without_an_external_id_by_email(): void
    {
        $unlinked = User::factory()->create(['email' => $this->legacyEmail, 'external_id' => null]);
        $this->fakeExternalApi($this->legacyEmail);

        $this->finalise()->assertForbidden();

        $this->assertNull($unlinked->fresh()->external_id);
    }

    public function test_email_differing_only_in_case_is_not_rewritten(): void
    {
        $existing = $this->existingUser();

        $this->authenticate($this->fakeExternalApi(strtoupper($this->legacyEmail)));

        $this->assertSame($this->legacyEmail, $existing->fresh()->email);
    }

    public function test_new_email_already_held_by_another_row_still_logs_the_user_in(): void
    {
        $existing = $this->existingUser();
        User::factory()->create(['email' => $this->placeholderEmail, 'external_id' => null]);

        $user = $this->authenticate($this->fakeExternalApi($this->placeholderEmail));

        $this->assertTrue($user->is($existing));
        $this->assertSame($this->legacyEmail, $existing->fresh()->email);
    }

    private function existingUser(): User
    {
        return User::factory()->create([
            'email' => $this->legacyEmail,
            'external_id' => (string) $this->externalId,
        ]);
    }

    private function fakeExternalApi(string $externalEmail, array $userClaims = []): string
    {
        $token = $this->makeJwtToken($externalEmail, [
            'user' => array_replace(['id' => $this->externalId], $userClaims),
        ]);

        Http::fake([
            'external.test/oauth/token' => Http::response(['token' => $token]),
            'external.test/api/v1/users/*' => Http::response([
                'message' => 'success',
                'data' => ['email' => $externalEmail, 'name' => 'Jane Doe'],
            ]),
        ]);

        return $token;
    }

    private function authenticate(string $token): ?User
    {
        $request = Request::create('/', 'GET', server: ['HTTP_AUTHORIZATION' => "Bearer {$token}"]);

        return app(IntegratedAuthenticationService::class)->authenticate($request);
    }

    private function finalise()
    {
        $this->enableMiddleware();

        return $this->withSession(['oauth_callback_code' => 'test-code'])
            ->postJson('/auth/callback/finalise');
    }
}
