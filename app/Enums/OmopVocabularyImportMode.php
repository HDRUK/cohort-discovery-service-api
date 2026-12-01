<?php

namespace App\Enums;

enum OmopVocabularyImportMode: string
{
    case FRESH = 'fresh';
    case APPEND = 'append';
}
