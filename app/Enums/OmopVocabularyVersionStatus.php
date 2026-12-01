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

    public function allowedNext(): array
    {
        return match ($this) {
            self::UPLOADING => [self::QUEUED, self::CANCELLED],
            self::QUEUED => [self::IMPORTING, self::FAILED, self::CANCELLED],
            self::IMPORTING => [self::READY, self::FAILED, self::CANCELLED],
            self::READY => [self::ACTIVATING],
            self::ACTIVATING => [self::ACTIVE, self::READY, self::ARCHIVED],
            self::ACTIVE => [self::ARCHIVED],
            self::ARCHIVED => [self::ACTIVATING],
            self::FAILED => [self::QUEUED, self::CANCELLED],
            self::CANCELLED => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedNext(), true);
    }

    public static function allowedBefore(self $to): array
    {
        return array_values(array_filter(self::cases(), fn (self $from) => $from->canTransitionTo($to)));
    }

    public function canBeActivated(): bool
    {
        return $this->canTransitionTo(self::ACTIVATING);
    }

    public function canBeCancelled(): bool
    {
        return $this->canTransitionTo(self::CANCELLED);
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
