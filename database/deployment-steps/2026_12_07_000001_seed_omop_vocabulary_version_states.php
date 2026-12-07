<?php

use App\DeploymentSteps\DeploymentStep;

return new class () extends DeploymentStep {
    public function handle(): void
    {
        $this->info('Seeding model states for OMOP vocabulary versions (StateSeeder)...');

        $this->call('db:seed', [
            '--class' => 'Database\\Seeders\\StateSeeder',
            '--force' => true,
        ]);

        $this->info('Seeded model states.');
    }
};
