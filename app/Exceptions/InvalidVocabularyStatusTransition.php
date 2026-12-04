<?php

namespace App\Exceptions;

use App\Enums\OmopVocabularyVersionStatus;
use LogicException;

class InvalidVocabularyStatusTransition extends LogicException
{
    public function __construct(int $versionId, OmopVocabularyVersionStatus $from, OmopVocabularyVersionStatus $to)
    {
        parent::__construct("Vocabulary version {$versionId} can't move from {$from->value} to {$to->value}.");
    }
}
