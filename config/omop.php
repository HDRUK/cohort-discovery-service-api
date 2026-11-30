<?php

return [

    'cdm_version' => env('OMOP_CDM_VERSION', '5.4'),

    'versions' => [
        'database_prefix' => env('OMOP_VERSION_DATABASE_PREFIX', 'omop_'),
        'lock_seconds' => (int) env('OMOP_VOCABULARY_LOCK_SECONDS', 600),
        'lock_wait_seconds' => (int) env('OMOP_VOCABULARY_LOCK_WAIT_SECONDS', 240),
    ],

];
