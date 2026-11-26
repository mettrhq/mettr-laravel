# livedash for Laravel

Sends a Laravel app's page views, events, errors and sign-ins to livedash, as
they happen. PHP 8.3+, Laravel 12 or 13.

## Install

The package is not on Packagist yet: add its repository to the app's
`composer.json` first.

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/alexbabintsev/livedash-laravel.git" }
]
```

```bash
composer require livedash/laravel:dev-main
```

The repository is private: Composer needs a GitHub token with read access,
on your machine (`composer config --global github-oauth.github.com <token>`)
and in a Docker build or CI job (`COMPOSER_AUTH` with
`{"github-oauth": {"github.com": "<token>"}}`, as a build secret).

Add the site's keys (livedash, site settings, "API keys") to `.env`:

```dotenv
LIVEDASH_SECRET_KEY=sk_live_...
LIVEDASH_PUBLIC_KEY=pk_live_...
```

and the script to the `<head>` of your layout:

```blade
@livedash
```

It sends from production only; set `LIVEDASH_ENABLED=true` to try it
elsewhere. To change the defaults:

```bash
php artisan vendor:publish --tag=livedash-config
```

## What it sends on its own

- **Page views, navigation, outbound clicks and presence**, from the browser
  script. The script and its events go through `/_live` on your own domain
  (`LIVEDASH_PROXY_PATH`), so ad blockers mostly leave them alone and each
  event carries your visitor's address and signed-in user. Set the path to
  null to talk to livedash directly instead.
- **Sign-ins and sign-ups** (`login`, `signup`), from Laravel's `Login` and
  `Registered` events.
- **404s and exceptions**, as errors. An exception is sent by its class only,
  never its message.
- **Failed queue jobs** (`job_failed`), with the job, queue and exception
  class.
- **Response times** of 5% of requests (`LIVEDASH_RESPONSE_TIME_SAMPLE`).

Each can be turned off under `track` in the config.

## Your own events

```php
use Livedash\Laravel\Facades\Live;

Live::event('upgrade', ['plan' => 'pro']);
```

Props are flat: up to 30, named with letters, digits, `_`, `.` or `-`, each
a string (up to 500 characters), number, boolean or null.

Events are sent in one batch after the response has gone, so visitors never
wait on livedash. In queue workers and console commands they go when the job
or command ends. To send through a queue instead, set `LIVEDASH_QUEUE` to a
queue connection.

## Staff

Define a gate and name it in `LIVEDASH_STAFF_GATE`: nothing is sent for
users it allows, from the server or through the proxy.

```php
Gate::define('livedash-staff', fn (User $user): bool => $user->is_admin);
```

A browser can also opt out on its own: `localStorage.livedash_ignore = "true"`.

## Importing history

Sites using `spatie/laravel-activitylog` can send their history:

```bash
php artisan livedash:import-activity-log --dry-run
php artisan livedash:import-activity-log --skip-causer=1,2
```

Rows are sent in id order, a thousand at a time, each with its own id, so a
second run adds nothing twice. If a run stops, it prints the `--after` to
resume from. `navigation/page_view` and `navigation/view` become page views,
`error/not_found` and `error/exception` errors, `auth/*` events of that name
(`register` as `signup`), and every other row an event named
`<log_name>.<description>` with the subject's type and id in its props.
`--skip-log` leaves out log names (`response_times,edge_cache,indexing` by
default: snapshots, not visits), `--timezone` says what zone `created_at`
was written in (the app's by default).

## Privacy

livedash uses the visitor's address to find the place and to tell visitors
apart, and keeps nothing of it. Messages of exceptions, request bodies and
headers other than the browser's user agent are never sent.

## Tests

```bash
composer install
composer test
```
