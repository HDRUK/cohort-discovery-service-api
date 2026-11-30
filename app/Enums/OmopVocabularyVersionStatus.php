<?php

namespace App\Enums;

enum OmopVocabularyVersionStatus: string
{
    case READY = 'ready';
    case ACTIVATING = 'activating';
    case ACTIVE = 'active';
    case ARCHIVED = 'archived';

    public function canBeActivated(): bool
    {
        return $this === self::READY || $this === self::ARCHIVED;
    }
}
