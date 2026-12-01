<?php

namespace App\Services\Authentication;

use App\Contracts\AuthenticationServiceInterface;
use App\Exceptions\IntegratedIdentityException;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;

class IntegratedAuthenticationService implements AuthenticationServiceInterface
{
    public function authenticate(Request $request): mixed
    {
        $tokenString = $request->bearerToken() ?? session('token');

        if (! $tokenString) {
            return null;
        }

        try {
            $signer = new Sha256();
            $key = InMemory::plainText(config('integrated.jwt_secret'));
            $config = Configuration::forSymmetricSigner($signer, $key);

            $token = $config->parser()->parse($tokenString);
            /** @phpstan-ignore-next-line */
            $userClaims = $token->claims()->get('user');
        } catch (\Throwable $e) {
            return null; // Invalid token
        }

        $externalId = isset($userClaims['id']) ? (string) $userClaims['id'] : null;
        if (blank($externalId)) {
            throw IntegratedIdentityException::missingExternalId();
        }

        // validate with external API
        $response = Http::withHeaders([
            'Accept' => 'application/json',
            'Authorization' => 'bearer '.$tokenString,
        ])->get(config('integrated.api_uri').'users/'.$externalId);

        if ($response->failed() || $response->json('message') !== 'success') {
            return null;
        }

        $userData = $response->json('data');

        $user = User::where('external_id', $externalId)->first();
        if (!$user) {
            $emailHolderId = User::where('email', $userData['email'])->value('id');
            if ($emailHolderId) {
                throw IntegratedIdentityException::emailHeldByAnotherUser($externalId, $emailHolderId);
            }

            $user = User::create([
                'email' => $userData['email'],
                'name' => $userData['name'],
                'external_id' => $externalId,
                // LS: Removed as integrated mode, and Hash::make added a fair latency that is avoidable in
                // this instance.
                'password' => '',
            ]);
        } else {
            $user->fill(['name' => $userData['name']]);
            $this->syncEmail($user, $userData['email']);

            if ($user->isDirty()) {
                $user->save();
            }
        }

        return $user;
    }

    private function syncEmail(User $user, string $email): void
    {
        if (strcasecmp($user->email, $email) === 0) {
            return;
        }

        if (User::where('email', $email)->whereKeyNot($user->id)->exists()) {
            Log::warning('Integrated user email not synced: the new email is held by another user', [
                'user_id' => $user->id,
                'external_id' => $user->external_id,
            ]);

            return;
        }

        $user->email = $email;
    }

    public function getRedirectUrlFromToken(string $tokenString): ?string
    {
        try {
            $signer = new Sha256();
            $key = InMemory::plainText(config('integrated.jwt_secret'));
            $config = Configuration::forSymmetricSigner($signer, $key);

            $token = $config->parser()->parse($tokenString);

            /** @phpstan-ignore-next-line */
            return $token->claims()->get('cohort_discovery_url');
        } catch (\Throwable $e) {
            return null; // Invalid token
        }
    }
}
