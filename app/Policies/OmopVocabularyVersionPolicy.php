<?php

namespace App\Policies;

use App\Models\OmopVocabularyVersion;
use App\Models\User;

class OmopVocabularyVersionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('admin');
    }

    public function activate(User $user, OmopVocabularyVersion $version): bool
    {
        return $user->hasRole('admin');
    }

    public function manage(User $user): bool
    {
        return $user->hasRole('admin');
    }
}
