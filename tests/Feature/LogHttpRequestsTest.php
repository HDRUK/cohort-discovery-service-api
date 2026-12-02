<?php

namespace Tests\Feature;

use App\Http\Middleware\LogHttpRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LogHttpRequestsTest extends TestCase
{
    #[Test]
    public function it_does_not_log_the_nextjob_route(): void
    {
        Log::spy();

        $this->sendThroughMiddleware('/api/v1/task/nextjob/COLLECTION-PID.a', 'task.nextjob');

        Log::shouldNotHaveReceived('info', ['Incoming Request', \Mockery::any()]);
    }

    #[Test]
    public function it_logs_routes_that_do_not_opt_out(): void
    {
        Log::spy();

        $this->sendThroughMiddleware('/api/v1/task/status/COLLECTION-PID', 'task.status');

        Log::shouldHaveReceived('info')->with('Incoming Request', \Mockery::any())->once();
    }

    #[Test]
    public function it_logs_requests_that_match_no_route(): void
    {
        Log::spy();

        $this->sendThroughMiddleware('/api/v1/no-such-endpoint', null);

        Log::shouldHaveReceived('info')->with('Incoming Request', \Mockery::any())->once();
    }

    private function sendThroughMiddleware(string $uri, ?string $routeName): void
    {
        $request = Request::create($uri);

        (new LogHttpRequests())->handle($request, function (Request $request) use ($routeName) {
            $request->setRouteResolver(fn () => $routeName ? Route::getRoutes()->getByName($routeName) : null);

            return response('', 204);
        });
    }
}
