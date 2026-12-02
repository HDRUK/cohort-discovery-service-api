<?php

namespace Tests\Feature;

use App\Http\Middleware\LogHttpRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LogHttpRequestsTest extends TestCase
{
    #[Test]
    public function it_does_not_log_bunny_nextjob_polls(): void
    {
        Log::spy();

        $this->sendThroughMiddleware('/api/v1/task/nextjob/COLLECTION-PID.a');

        Log::shouldNotHaveReceived('info', ['Incoming Request', \Mockery::any()]);
    }

    #[Test]
    public function it_still_logs_other_task_routes(): void
    {
        Log::spy();

        $this->sendThroughMiddleware('/api/v1/task/status/COLLECTION-PID');

        Log::shouldHaveReceived('info')->with('Incoming Request', \Mockery::any())->once();
    }

    private function sendThroughMiddleware(string $uri): void
    {
        (new LogHttpRequests())->handle(Request::create($uri), fn () => response('', 204));
    }
}
