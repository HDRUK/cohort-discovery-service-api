<?php

namespace App\Enums\OmopVocabulary;

enum ImportPhase: string
{
    case PLAN = 'plan';
    case LOAD = 'load';
    case INDEX = 'index';
    case FINALISE = 'finalise';

    public function next(): ?self
    {
        return match ($this) {
            self::PLAN, self::FINALISE => null,
            self::LOAD => self::INDEX,
            self::INDEX => self::FINALISE,
        };
    }
}
