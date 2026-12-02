<?php

namespace Tests\Feature;

use App\Console\Commands\Dispatchers\ApiCommandDispatcher;
use App\Models\RequestAudit;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RequestAuditPruneTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        DB::table('request_audits')->truncate();
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00'));

        $this->insertAudit('seven-months-old', now()->subMonths(7));
        $this->insertAudit('four-months-old', now()->subMonths(4));
        $this->insertAudit('two-months-old', now()->subMonths(2));
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function it_deletes_nothing_while_the_retention_flag_is_off(): void
    {
        Feature::deactivate('request-audit-retention');

        $this->runPrune();

        $this->assertSame(['seven-months-old', 'four-months-old', 'two-months-old'], $this->remainingUris());
    }

    #[Test]
    public function it_deletes_audits_older_than_three_months_by_default(): void
    {
        Feature::activate('request-audit-retention');

        $this->runPrune();

        $this->assertSame(['two-months-old'], $this->remainingUris());
    }

    #[Test]
    public function it_honours_the_configured_retention_months(): void
    {
        Feature::activate('request-audit-retention');
        config(['system.request_audit_retention_months' => 6]);

        $this->runPrune();

        $this->assertSame(['four-months-old', 'two-months-old'], $this->remainingUris());
    }

    #[Test]
    public function it_deletes_nothing_when_the_retention_months_are_not_positive(): void
    {
        Feature::activate('request-audit-retention');
        config(['system.request_audit_retention_months' => 0]);

        $this->runPrune();

        $this->assertSame(['seven-months-old', 'four-months-old', 'two-months-old'], $this->remainingUris());
    }

    #[Test]
    public function it_deletes_every_audit_when_all_are_older_than_the_retention(): void
    {
        Feature::activate('request-audit-retention');
        config(['system.request_audit_retention_months' => 1]);
        RequestAudit::where('uri', 'two-months-old')->delete();

        $this->runPrune();

        $this->assertSame([], $this->remainingUris());
    }

    private function runPrune(): void
    {
        app(ApiCommandDispatcher::class)->run('request-audit-prune', []);
    }

    private function remainingUris(): array
    {
        return RequestAudit::orderBy('id')->pluck('uri')->all();
    }

    private function insertAudit(string $uri, Carbon $createdAt): void
    {
        DB::table('request_audits')->insert([
            'method' => 'GET',
            'uri' => $uri,
            'status' => 200,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
