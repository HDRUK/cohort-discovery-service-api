<?php

return [

    /*
     |--------------------------------------------------------------------------
     | Default states you can override in your app
     |--------------------------------------------------------------------------
     */
    'states' => [
        'draft',
        'pending',
        'active',
        'rejected',
        'suspended',
        'uploading',
        'queued',
        'planning',
        'loading',
        'indexing',
        'finalising',
        'ready',
        'activating',
        'archived',
        'failed',
    ],

    /*
     |--------------------------------------------------------------------------
     | Whether transition rules are enforced
     |--------------------------------------------------------------------------
     */
    'transitions_enforced' => true,
];
