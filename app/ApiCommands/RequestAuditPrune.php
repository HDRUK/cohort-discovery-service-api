<?php

namespace App\ApiCommands;

use App\Contracts\ApiCommand;
use App\Jobs\PruneRequestAudits;

class RequestAuditPrune implements ApiCommand
{
    public function rules(): array
    {
        return [];
    }

    public function handle(array $validated): mixed
    {
        PruneRequestAudits::dispatch();

        return null;
    }
}
