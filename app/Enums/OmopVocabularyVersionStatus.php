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

    public function allowedNext(): array
    {
        return match ($this) {
            self::UPLOADING => [self::QUEUED, self::FAILED],
            self::QUEUED => [self::IMPORTING, self::FAILED],
            self::IMPORTING => [self::READY, self::FAILED],
            self::READY => [self::ACTIVATING],
            self::ACTIVATING => [self::ACTIVE, self::READY, self::ARCHIVED],
            self::ACTIVE => [self::ARCHIVED],
            self::ARCHIVED => [self::ACTIVATING],
            self::FAILED => [self::QUEUED],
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
}
