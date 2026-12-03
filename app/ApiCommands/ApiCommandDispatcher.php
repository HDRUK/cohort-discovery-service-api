<?php

namespace App\ApiCommands;

use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ApiCommandDispatcher
{
    protected array $commands = [
        'distributions-collector' => \App\ApiCommands\DistributionsCollector::class,
        'collection-no-activity-monitor' => \App\ApiCommands\CollectionNoActivityMonitor::class,
        'task-cleanup-job' => \App\ApiCommands\TaskCleanup::class,
        'collection-task-backlog-monitor' => \App\ApiCommands\CollectionTaskBacklogMonitor::class,
        'request-audit-prune' => \App\ApiCommands\RequestAuditPrune::class,
    ];

    public function run(string $command, array $input)
    {
        if (! array_key_exists($command, $this->commands)) {
            throw new NotFoundHttpException('Command [ '.$command.'] not found.');
        }

        $commandClass = $this->commands[$command];
        /** @var \App\Contracts\ApiCommand $instance */
        $instance = app($commandClass);

        $validator = Validator::make($input, $instance->rules());
        $validator->validate();

        return $instance->handle($input);
    }
}
