<?php

namespace App\Exceptions;

use RuntimeException;

class VocabularyImportException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'invalid_import')
    {
        parent::__construct($message);
    }
}
