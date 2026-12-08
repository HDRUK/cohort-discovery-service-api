<?php

return [

    'cdm_version' => env('OMOP_CDM_VERSION', '5.4'),

    'versions' => [
        'database_prefix' => env('OMOP_VERSION_DATABASE_PREFIX', 'omop_'),
        'lock_seconds' => (int) env('OMOP_VOCABULARY_LOCK_SECONDS', 600),
        'lock_wait_seconds' => (int) env('OMOP_VOCABULARY_LOCK_WAIT_SECONDS', 240),
    ],

    'imports' => [
        'disk' => env('OMOP_VOCABULARY_IMPORT_DISK', env('FILESYSTEM_DISK', 'local')),
        'path_prefix' => env('OMOP_VOCABULARY_IMPORT_PATH_PREFIX', 'vocabulary-imports'),
        'queue_connection' => env('OMOP_VOCABULARY_QUEUE_CONNECTION', 'sync'),
        'queue' => env('OMOP_VOCABULARY_QUEUE', 'vocabulary'),
        'chunk_size_mb' => (int) env('OMOP_VOCABULARY_CHUNK_SIZE_MB', 32),
        'load_method' => env('OMOP_VOCABULARY_LOAD_METHOD', 'auto'),
        'index_timeout_seconds' => (int) env('OMOP_VOCABULARY_INDEX_TIMEOUT_SECONDS', 1800),
    ],

];
