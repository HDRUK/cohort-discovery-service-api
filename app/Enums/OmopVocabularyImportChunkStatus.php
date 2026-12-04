<?php

namespace App\Enums;

enum OmopVocabularyImportChunkStatus: string
{
    case PENDING = 'pending';
    case RUNNING = 'running';
    case DONE = 'done';
    case FAILED = 'failed';
}
