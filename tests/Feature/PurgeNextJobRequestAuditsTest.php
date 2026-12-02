<?php

namespace Tests\Feature;

use App\Jobs\PurgeNextJobRequestAudits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PurgeNextJobRequestAuditsTest extends TestCase
{
    private const NEXTJOB_URI = '/api/v1/task/nextjob/COLLECTION-PID.a';

    private const STATUS_URI = '/api/v1/task/status/COLLECTION-PID';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('request_audits')->truncate();
    }

    #[Test]
    public function it_deletes_nextjob_rows_up_to_the_ceiling_across_several_runs(): void
    {
        $this->insertAudit(1, self::NEXTJOB_URI);
        $this->insertAudit(2, self::STATUS_URI);
        $this->insertAudit(600_000, self::NEXTJOB_URI);
        $this->insertAudit(600_001, '/api/v1/queries');
        $this->insertAudit(1_200_000, self::NEXTJOB_URI);
        $this->insertAudit(1_200_001, self::NEXTJOB_URI);

        PurgeNextJobRequestAudits::dispatch(1, 1_200_000);

        $this->assertSame(
            [2, 600_001, 1_200_001],
            DB::table('request_audits')->orderBy('id')->pluck('id')->all()
        );
    }

    #[Test]
    public function the_deployment_step_purges_up_to_the_highest_id_at_deploy_time(): void
    {
        Queue::fake();
        $this->insertAudit(5, self::NEXTJOB_URI);
        $this->insertAudit(9, self::STATUS_URI);

        $this->runDeploymentStep();

        Queue::assertPushed(
            PurgeNextJobRequestAudits::class,
            fn (PurgeNextJobRequestAudits $job) => $job->fromId === 5 && $job->upToId === 9
        );
    }

    #[Test]
    public function the_deployment_step_does_nothing_when_there_are_no_audits(): void
    {
        Queue::fake();

        $this->runDeploymentStep();

        Queue::assertNothingPushed();
    }

    private function runDeploymentStep(): void
    {
        $step = require database_path('deployment-steps/2026_12_02_000001_purge_nextjob_request_audits.php');
        $step->handle();
    }

    private function insertAudit(int $id, string $uri): void
    {
        DB::table('request_audits')->insert([
            'id' => $id,
            'method' => 'GET',
            'uri' => $uri,
            'status' => 204,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
