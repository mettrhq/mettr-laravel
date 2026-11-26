<?php

declare(strict_types=1);

return [

    // Off by default outside production: local and test traffic stays home.
    'enabled' => (bool) env('LIVEDASH_ENABLED', env('APP_ENV') === 'production'),

    // Where livedash runs.
    'endpoint' => rtrim((string) env('LIVEDASH_ENDPOINT', 'https://livedash.app'), '/'),

    // The site's keys, from its settings in livedash. The secret key stays on
    // the server; the public key goes into pages through @livedash.
    'secret_key' => env('LIVEDASH_SECRET_KEY'),
    'public_key' => env('LIVEDASH_PUBLIC_KEY'),

    // The browser script and its events go through this path on your own
    // domain, so ad blockers mostly let them through and the events carry
    // your visitors' address and signed-in user. Null serves the script
    // from livedash directly.
    'proxy_path' => env('LIVEDASH_PROXY_PATH', '_live'),

    // A gate (Gate::define) that marks staff: their visits and events are
    // not sent at all.
    'staff_gate' => env('LIVEDASH_STAFF_GATE'),

    // What is sent on its own.
    'track' => [
        'logins' => true,
        'signups' => true,
        'not_found' => true,
        'exceptions' => true,
        'failed_jobs' => true,
    ],

    // The share of requests whose response time is sent (0 to 1).
    'response_time_sample' => (float) env('LIVEDASH_RESPONSE_TIME_SAMPLE', 0.05),

    // Send after the response (null), or through this queue connection.
    'queue' => env('LIVEDASH_QUEUE'),

    // Seconds to wait for livedash before giving up on a batch.
    'timeout' => 3,

];
