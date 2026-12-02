<?php

namespace Tests\Feature;

use App\Models\RequestAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RequestAuditExclusionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        DB::table('request_audits')->truncate();
        $this->enableMiddleware();
        Log::spy();
    }

    #[Test]
    public function nextjob_polls_are_neither_audited_nor_logged(): void
    {
        $this->getJson('/api/v1/task/nextjob/COLLECTION-PID.a');

        $this->assertSame(0, RequestAudit::count());
        Log::shouldNotHaveReceived('info', ['Incoming Request', \Mockery::any()]);
    }

    #[Test]
    public function other_requests_are_still_audited_and_logged(): void
    {
        $this->getJson('/api/v1/no-such-endpoint');

        $this->assertSame(['/api/v1/no-such-endpoint'], RequestAudit::pluck('uri')->all());
        Log::shouldHaveReceived('info')->with('Incoming Request', \Mockery::any())->once();
    }
}
