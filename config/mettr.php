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

    // The user's attribute mettr knows them by, such as "uid" or "ulid":
    // null for the id Laravel signs them in with. Without the proxy it is
    // written in the page, so an app whose ids are a count may name another.
    // Send the same one with your own events and your billing's metadata; a
    // user with nothing under it is sent as nobody.
    'user_key' => env('METTR_USER_KEY'),

    // What is sent on its own.
    'track' => [
        'logins' => true,
        'signups' => true,
        'not_found' => true,
        'exceptions' => true,
        'failed_jobs' => true,
        // A crawler's request (search engines, AI crawlers, SEO tools, link
        // previews): its page and status, for the crawler panels. Crawlers
        // seldom run the browser script, so only the server sees them.
        // mettr keeps them apart and does not count them as events.
        'crawlers' => true,
    ],

    // The user agents sent as crawler visits: a quick filter held to the
    // list of bots mettr's door knows, so people's requests stay home;
    // mettr names each crawler, "Other bot" when it knows none by that name.
    'crawler_pattern' => '/(?:^|[^c]u|[^u])bot|crawl|rowler|spider|slurp|facebookexternalhit|facebookcatalog|embedly|iframely|whatsapp|perplexity|chatgpt|claude|anthropic|cohere|diffbot|bytespider|meta-external|uptime|pingdom|statuscake|site24x7|checkly|screaming frog|feed|rss|monitor|check|fetch|(?:^|[^m])scan|scrap|validator|health|inspect|probe|preview|proxy|agent|research|analy[sz]|audit|exporter|prerender|thumbnail|favicon|-user\b|-extended|-ai\b|index|grabber|parser|[-:]search\b|search ?console|mnogosearch|searcher|synthetic|nagios|prometheus|grafana|wordpress|google-|gemini|mistral|devin|manus|kimi|archive|dcv|verif|ssl|security|masscan|zgrab|gobuster|httpx|colly|scrapy|heritrix|\bk6\b|apachebench|wappalyzer|builtwith|gtmetrix|siteimprove|sitebulb|seobility|seokicks|sistrix|backlink|link ?checker|linkwalker|catchpoint|dynatrace|ruxit|thousandeyes|munin|collectd|prtg|nodeping|httpmon|yottaa|uptimia|montastic|mshots|xenforo|yourls|matomo|phpmyadmin|tineye|grammarly|asana|bluesky|friendica|castopod|substack|bloglovin|bloglines|netvibes|feedly|inoreader|simplepie|magpie|freshrss|tiny tiny|commafeed|meltwater|muckrack|sprinklr|datanyze|dataprovider|lycos|startpagina|wikido|pagepeeker|webthumbnail|miniature|shopalike|shopwiki|amzn|novaact|buyforme|copilot|character-ai|phantomas|spinn3r|sitesucker|detectify|assetnote|recordedfuture|valimail|paypal ipn|seekport|mixnode|webmon|browsershots|twingly|opengraph|img2dataset|whatcms|hypestat|marketgoo|wpmu dev|ezgif|functionize|-google|owler|lookup|domain|measurement|detector|dummy connection|bubing|webzio|sparkler|nuzzel|blogtrottr|bazqux|addthis|arachni|l9tcpid|l9explore|xpanse|barracuda|clickagy|workona|apps script|ltx71|riddler|adbeat|dataxu|pingadmin|webdatastats|cincraw|abonti|internetmeasurement|adstxt|macocu|pigafetta|cotoyogi|sbider|imagesift|evc-batch|ezooms|kouio|wotbox|vagabondo|tracemyfile|brandverity|emailwolf|hackermention|htmlyse|fontradar|copyvio|rootevidence|prorata|poggio|googleother|yandex|qwantify|yeti|mastodon/i',

    // Requests that send nothing at all, as Request::is() reads them: the
    // health check a container platform calls every few seconds. No event
    // is sent during them, neither the SDK's (404, timing, sign-in,
    // exception) nor yours; subscriptions still are.
    'ignore' => ['up'],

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

    // Calls to your own MCP server, through the mettr.mcp middleware on its
    // route: the tool, resource or prompt, the client, the outcome and the
    // time. "errors" keeps a failed call's message (its first 200
    // characters); off by default, as a message may quote what the user's
    // assistant sent.
    'mcp' => [
        'errors' => (bool) env('METTR_MCP_ERRORS', false),
    ],

];
