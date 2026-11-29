<?php

declare(strict_types=1);

return [

    // Off by default outside production: local and test traffic stays home.
    'enabled' => (bool) env('METTR_ENABLED', env('APP_ENV') === 'production'),

    // Where mettr runs.
    'endpoint' => rtrim((string) env('METTR_ENDPOINT', 'https://mettr.app'), '/'),

    // The site's keys, from its settings in mettr. The secret key stays on
    // the server; the public key goes into pages through @mettr.
    'secret_key' => env('METTR_SECRET_KEY'),
    'public_key' => env('METTR_PUBLIC_KEY'),

    // The browser script and its events go through this path on your own
    // domain, so ad blockers mostly let them through and the events carry
    // your visitors' address and signed-in user. Null serves the script
    // from mettr directly.
    'proxy_path' => env('METTR_PROXY_PATH', '_live'),

    // A gate (Gate::define) that marks staff: their visits and events are
    // not sent at all.
    'staff_gate' => env('METTR_STAFF_GATE'),

    // What is sent on its own.
    'track' => [
        'logins' => true,
        'signups' => true,
        'not_found' => true,
        'exceptions' => true,
        'failed_jobs' => true,
    ],

    // The share of requests whose response time is sent (0 to 1).
    'response_time_sample' => (float) env('METTR_RESPONSE_TIME_SAMPLE', 0.05),

    // Send after the response (null), or through this queue connection.
    'queue' => env('METTR_QUEUE'),

    // Seconds to wait for mettr before giving up on a batch.
    'timeout' => 3,

    // An app that logs its product events with spatie/laravel-activitylog:
    // send them as they are written, named as mettr:import-activity-log
    // names them. Page views, errors and sign-ins are left out (the SDK
    // sends those itself), and so are the logs in "skip".
    'activity_log' => [
        'live' => (bool) env('METTR_ACTIVITY_LOG', false),
        'skip' => ['auth', 'response_times', 'edge_cache', 'indexing'],
    ],

];
