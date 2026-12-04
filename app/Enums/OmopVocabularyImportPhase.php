<?php

namespace App\Enums;

enum OmopVocabularyImportPhase: string
{
    case PLAN = 'plan';
    case COPY = 'copy';
    case LOAD = 'load';
    case INDEX = 'index';
    case FINALISE = 'finalise';
    case DELTA = 'delta';
    case IMPACT = 'impact';

    public function next(): ?self
    {
        return match ($this) {
            self::PLAN, self::IMPACT => null,
            self::COPY => self::LOAD,
            self::LOAD => self::INDEX,
            self::INDEX => self::FINALISE,
            self::FINALISE => self::DELTA,
            self::DELTA => self::IMPACT,
        };
    }
}
