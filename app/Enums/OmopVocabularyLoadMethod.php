<?php

namespace App\Enums;

enum OmopVocabularyLoadMethod: string
{
    case BULK = 'bulk';
    case STREAM = 'stream';
}
