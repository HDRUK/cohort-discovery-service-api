<?php

namespace Tests\Feature;

use App\Http\Middleware\AuditRequests;
use App\Models\RequestAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
    public function it_does_not_audit_bunny_nextjob_polls(): void
    {
        $this->sendThroughMiddleware('/api/v1/task/nextjob/COLLECTION-PID.a');

        $this->assertSame(0, RequestAudit::count());
    }

    #[Test]
    public function it_still_audits_other_task_routes(): void
    {
        $this->sendThroughMiddleware('/api/v1/task/status/COLLECTION-PID');

        $this->assertSame(1, RequestAudit::count());
        $this->assertSame('/api/v1/task/status/COLLECTION-PID', RequestAudit::first()->uri);
    }

    private function sendThroughMiddleware(string $uri): void
    {
        (new AuditRequests())->handle(Request::create($uri), fn () => response('', 204));
    }
}
