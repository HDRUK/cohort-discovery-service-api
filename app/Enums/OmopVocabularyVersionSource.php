<?php

namespace App\Enums;

enum OmopVocabularyVersionSource: string
{
    case BASELINE = 'baseline';
    case UPLOAD = 'upload';
    case CLI = 'cli';
}
