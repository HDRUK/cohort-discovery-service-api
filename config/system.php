<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Collection Hosts Key Salts
    |--------------------------------------------------------------------------
    | These salts are used for hashing client keys for collection hosts.
    | Ensure these are set in your environment file for security.
    */
    'salt_1' => env('COLLECTION_HOSTS_KEY_SALT_1'),
    'salt_2' => env('COLLECTION_HOSTS_KEY_SALT_2'),

    /*
    |--------------------------------------------------------------------------
    | Client Basic Authentication
    |--------------------------------------------------------------------------
    | This setting enables or disables basic authentication for clients.
    | It is recommended to keep this enabled for enhanced security.
    |
    */
    'basic_auth_enabled' => env('CLIENT_BASIC_AUTH_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Application operation mode
    |--------------------------------------------------------------------------
    | This setting determines the operation mode of the application.
    | It can be set to 'standalone' or 'integrated' based on your need.
    |
    | Supported modes: "standalone", "integrated"
    |
    | Default: "standalone"
    |
    | In standalone mode, the application operates independently and uses its
    | own database and resources. In integrated mode, it connects to external
    | services and databases as part of a larger system.
    |
    */
    'operation_mode' => env('APP_OPERATION_MODE', 'standalone'),
    'standalone_jwt_ttl_minutes' => (int)env('STANDALONE_JWT_TTL_MINUTES', 60),

    /*
    |--------------------------------------------------------------------------
    | Demo user password
    |--------------------------------------------------------------------------
    | This is the default password to apply to the demonstration user.
    | If one is not set, this is defaulted to use d3m0User_!
    |
    */
    'demo_user_email' => env('DEMO_USER_EMAIL', 'demo.user@domain.com', ),
    'demo_user_password' => env('DEMO_USER_PASSWORD', 'd3m0User_!'),

    'demo_researcher_email' => env('DEMO_RESEARCHER_EMAIL', 'demo.researcher@domain.com', ),
    'demo_researcher_password' => env('DEMO_RESEARCHER_PASSWORD', 'd3m0User_!'),

    'collection_inactivity_minutes' => env('COLLECTION_INACTIVITY_MINUTES', 30),

    'collection_health_max_bins' => (int)env('COLLECTION_HEALTH_MAX_BINS', 2000),

    /*
    |--------------------------------------------------------------------------
    | Collection pending task backlog
    |--------------------------------------------------------------------------
    | The maximum number of unfinished tasks a single collection may hold. Once
    | reached, further tasks for that collection are failed immediately rather
    | than queued, and the collection is suspended by the backlog monitor. The
    | warning limit is the soft threshold that alerts before anything is blocked.
    |
    */
    'collection_pending_task_limit' => (int) env('CDS_COLLECTION_PENDING_TASK_LIMIT', 50),
    'collection_pending_task_warning_limit' => (int) env('CDS_COLLECTION_PENDING_TASK_WARNING_LIMIT', 10),

    'request_audit_retention_months' => (int) env('CDS_REQUEST_AUDIT_RETENTION_MONTHS', 3),

    'default_adult_age_min' => (int)env('DEFAULT_ADULT_AGE_MIN', 18),
    'default_child_age_max' => (int)env('DEFAULT_CHILD_AGE_MAX', 17),

    /*
    |--------------------------------------------------------------------------
    | Demographic age band bounds
    |--------------------------------------------------------------------------
    | The full range of a person's age, used to clamp the demographics age
    | band extracted from NLP and to detect when an age band is unconstrained
    | (i.e. covers the whole range, so no BUNNY rule needs to be emitted).
    |
    */
    'demographic_age_min' => (int)env('DEMOGRAPHIC_AGE_MIN', 0),
    'demographic_age_max' => (int)env('DEMOGRAPHIC_AGE_MAX', 120),

    'distribution_batch_file_size' => (int)env('DISTRIBUTION_BATCH_FILE_SIZE', 500),
];
