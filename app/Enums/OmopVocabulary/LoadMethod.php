<?php

namespace App\Enums\OmopVocabulary;

enum LoadMethod: string
{
    case BULK = 'bulk';
    case STREAM = 'stream';
}
