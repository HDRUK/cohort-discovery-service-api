<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class IntegratedIdentityException extends Exception
{
    public static function missingExternalId(): self
    {
        return new self('Integrated token carries no external user id');
    }

    public static function emailHeldByAnotherUser(string $externalId, int $localUserId): self
    {
        return new self(
            "External user {$externalId} has no local account and their email is held by local user {$localUserId}"
        );
    }

    public function report(): void
    {
        Log::warning($this->getMessage());
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => 'User authentication failed.'], 403);
    }
}
