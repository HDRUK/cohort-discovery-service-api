<?php

namespace App\Enums;

enum OmopVocabularyVersionSource: string
{
    case BASELINE = 'baseline';
    case CLI = 'cli';
}
