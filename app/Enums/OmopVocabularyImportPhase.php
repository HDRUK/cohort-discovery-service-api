<?php

namespace App\Enums;

enum OmopVocabularyImportPhase: string
{
    case PLAN = 'plan';
    case COPY = 'copy';
    case LOAD = 'load';
    case FINALISE = 'finalise';

    public function next(): ?self
    {
        return match ($this) {
            self::PLAN, self::FINALISE => null,
            self::COPY => self::LOAD,
            self::LOAD => self::FINALISE,
        };
    }
}
