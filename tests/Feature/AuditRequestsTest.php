<?php

namespace Tests\Feature;

use App\Http\Middleware\AuditRequests;
use App\Models\RequestAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AuditRequestsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        DB::table('request_audits')->truncate();
    }

    #[Test]
    public function it_does_not_audit_the_nextjob_route(): void
    {
        $this->sendThroughMiddleware('/api/v1/task/nextjob/COLLECTION-PID.a', 'task.nextjob');

        $this->assertSame(0, RequestAudit::count());
    }

    #[Test]
    public function it_audits_routes_that_do_not_opt_out(): void
    {
        $this->sendThroughMiddleware('/api/v1/task/status/COLLECTION-PID', 'task.status');

        $this->assertSame(['/api/v1/task/status/COLLECTION-PID'], RequestAudit::pluck('uri')->all());
    }

    #[Test]
    public function it_audits_requests_that_match_no_route(): void
    {
        $this->sendThroughMiddleware('/api/v1/no-such-endpoint', null);

        $this->assertSame(['/api/v1/no-such-endpoint'], RequestAudit::pluck('uri')->all());
    }

    private function sendThroughMiddleware(string $uri, ?string $routeName): void
    {
        $request = Request::create($uri);
        $request->setRouteResolver(fn () => $routeName ? Route::getRoutes()->getByName($routeName) : null);

        (new AuditRequests())->handle($request, fn () => response('', 204));
    }
}
