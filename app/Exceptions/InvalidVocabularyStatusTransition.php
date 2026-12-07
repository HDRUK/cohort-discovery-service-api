<?php

namespace App\Exceptions;

use LogicException;

class InvalidVocabularyStatusTransition extends LogicException
{
    public function __construct(int $versionId, ?string $from, string $to)
    {
        parent::__construct("Vocabulary version {$versionId} can't move from ".($from ?? 'no status')." to {$to}.");
    }
}
