<?php

namespace App\Enums\OmopVocabulary;

enum VersionSource: string
{
    case BASELINE = 'baseline';
    case CLI = 'cli';
}
