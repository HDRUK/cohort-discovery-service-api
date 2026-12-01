<?php

namespace App\Enums;

enum OmopVocabularyVersionStatus: string
{
    case UPLOADING = 'uploading';
    case QUEUED = 'queued';
    case IMPORTING = 'importing';
    case READY = 'ready';
    case ACTIVATING = 'activating';
    case ACTIVE = 'active';
    case ARCHIVED = 'archived';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';

    public function canBeActivated(): bool
    {
        return $this === self::READY || $this === self::ARCHIVED;
    }

    public function canBeCancelled(): bool
    {
        return in_array($this, [self::UPLOADING, self::QUEUED, self::IMPORTING, self::FAILED], true);
    }

    public function canBeDeleted(): bool
    {
        return in_array($this, [self::READY, self::ARCHIVED, self::FAILED, self::CANCELLED], true);
    }

    public function canBeBase(): bool
    {
        return in_array($this, [self::READY, self::ACTIVE, self::ARCHIVED], true);
    }
}
