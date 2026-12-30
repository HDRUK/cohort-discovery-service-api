<?php

namespace App\Policies;

use App\Models\User;

class CustodianNetworkPolicy
{
    public function manage(User $user): bool
    {
        return $user->hasRole('admin');
    }
}
