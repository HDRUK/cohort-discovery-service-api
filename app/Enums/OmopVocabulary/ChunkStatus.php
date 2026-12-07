<?php

namespace App\Enums\OmopVocabulary;

enum ChunkStatus: string
{
    case PENDING = 'pending';
    case RUNNING = 'running';
    case DONE = 'done';
    case FAILED = 'failed';
}
