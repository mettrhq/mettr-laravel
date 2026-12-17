# mettr for Laravel

Sends a Laravel app's page views, events, errors and sign-ins to mettr, as
they happen. PHP 8.3+, Laravel 12 or 13.

## Install

```bash
composer require mettr/laravel
```

Add the site's keys (mettr, site settings, "Tracking") to `.env`:

```dotenv
METTR_SECRET_KEY=sk_...
METTR_PUBLIC_KEY=pk_...
```

and the script to the `<head>` of your layout:

```blade
@mettr
```

It sends from production only; set `METTR_ENABLED=true` to try it
elsewhere. To change the defaults:

```bash
php artisan vendor:publish --tag=mettr-config
```

## What it sends on its own

- **Page views, navigation, outbound clicks, scroll depth and time on page,
  Web Vitals, JavaScript errors and presence**, from the browser script. The script and its events go through `/_live` on your own domain
  (`METTR_PROXY_PATH`), so ad blockers mostly leave them alone and each
  event carries your visitor's address and signed-in user. Set the path to
  null to talk to mettr directly instead: `@mettr` then names the user
  signed in on the tag with their id's signature (`Mettr::userSignature()`,
  made with your secret key), which mettr checks before it takes the id.
- **Sign-ins and sign-ups** (`login`, `signup`), from Laravel's `Login` and
  `Registered` events.
- **404s and exceptions**, as errors. An exception is sent by its class only,
  never its message. Each goes with the page the visitor came from (the
  `Referer` header), so mettr tells a broken link on your own site from a
  scanner's guess.
- **Failed queue jobs** (`job_failed`), with the job, queue and exception
  class.
- **Response times** of 5% of requests (`METTR_RESPONSE_TIME_SAMPLE`).
- **Crawler visits** (`crawl`): each request whose user agent matches
  `crawler_pattern` (search engines, AI crawlers and assistants, SEO
  tools, link previews, feed readers, uptime checks and scanners), with
  its page and HTTP status. The pattern is a quick filter held to the
  list of bots mettr's door knows; mettr names the crawler ("Other bot"
  when it knows none by that name), checks it against its owner's network
  where it can, keeps crawls apart from your visitors and does not count
  them as events.

Each can be turned off under `track` in the config. The paths under
`ignore` (the health check, `up`, by default) send nothing: no event at
all leaves during such a request, neither the SDK's own (404s, response
times, sign-ins, exceptions) nor yours from `Mettr::event()`. Add a wall
screen's polling or an internal dashboard there. A webhook handler whose
events you want belongs outside it. Subscriptions are still sent.

## Your own events

```php
use Mettr\Laravel\Facades\Mettr;

Mettr::event('upgrade', ['plan' => 'pro']);
```

Props are flat: up to 30, named with letters, digits, `_`, `.` or `-`, each
a string (up to 500 characters), number, boolean or null.

An event's page is the request's, except for a request that is not a GET
whose Referer is a page of this site: a Livewire action (`/livewire/update`),
a form or a page's own fetch is put on the page that made it. Give the page
yourself when you know better, and a user id when nobody is signed in yet
(a sign-up):

```php
Mettr::event('like', ['wallpaper' => 42], url: $wallpaperUrl);
Mettr::event('signup', userId: (string) $user->id);
```

mettr takes tokens, signatures and email addresses out of every address
before it keeps one (a password reset link, an email verification link).

In the browser, `window.mettr('event', …)` sends an event and
`window.mettr('set', …)` adds props to every page view and event after it
(a test's variant, say): see
[the browser script](https://mettr.app/docs/browser-script#props-on-every-event).
Set a visitor's own values there, in the browser: written into the HTML by
`@mettr` or your views, they would be shared by everyone once a page is
cached at the edge. The proxy route passes them on as they come.

Events are sent in one batch after the response has gone, so visitors never
wait on mettr. In queue workers and console commands they go when the job
or command ends. To send through a queue instead, set `METTR_QUEUE` to a
queue connection; the jobs wait there encrypted with your app's key, since
they carry visitors' addresses.

An app that already logs its clicks, downloads and likes with
`spatie/laravel-activitylog` can send them as they are written instead:
set `METTR_ACTIVITY_LOG=true`. Each row is named as the history import
names it (`engagement.download`, `ui.quick_view`), so live and imported
events read the same. Page views, errors and sign-ins are left out, as the
SDK sends those itself, and so are the logs in `mettr.activity_log.skip`
(`auth`, `response_times`, `edge_cache`, `indexing`); a row caused by
staff is not sent.

## Subscriptions

For MRR when your billing is your own (anything but Stripe or Paddle,
which mettr reads itself), send each subscription as it is now, whenever
it changes (an observer on your subscription model is a good place), and
every subscription once for the history:

```php
Mettr::subscription(
    id: (string) $subscription->id,
    status: 'active',           // active, past_due, trialing, paused, canceled
    amount: 19.00,              // each cycle, before tax, in the main unit
    currency: 'USD',
    interval: 'month',          // day, week, month, year
    userId: (string) $subscription->user_id,
    plan: 'Pro',
    startedAt: $subscription->created_at,
    canceledAt: $subscription->ended_at,  // when it stopped paying
    changedAt: null,            // when it became as sent; now if null
);
```

The first one connects the site's revenue to your own billing. They go
like events: after the response, or through `METTR_QUEUE`; several at once
with `Mettr::subscriptions([...])`, as mettr's API takes them. Staff are
not left out here: a subscription is billing, not a visit.

## Your MCP server

If your app runs an MCP server (with `laravel/mcp` or any other package),
put the `mettr.mcp` middleware first on its route, before the auth
middleware, so the 401 that sends a client to sign in is counted too:

```php
Mcp::web('/mcp', AppServer::class)->middleware(['mettr.mcp', 'auth:api']);
```

Each call an AI assistant makes is sent as an event: `mcp.connect` (the
handshake), `mcp.tool`, `mcp.resource` and `mcp.prompt`, with the tool's,
resource's or prompt's name, the client (Claude, ChatGPT, Cursor…), its
version, the protocol, how the call ended (`ok`, `tool_error`, `error`,
`sign_in`, `forbidden`, `throttled`, `failed`), the HTTP status of a
failure, the JSON-RPC error code and the time it took. Lists and pings are
not sent. The MCP panels read them with mettr's Pro plan.

The arguments and what came back are never sent. A failed call's message
is sent only with `METTR_MCP_ERRORS=true` (its first 200 characters), as it
may quote what the user's assistant sent. The client's address and user
agent are not sent either: they are the assistant's servers', not the
person's, so mettr counts the person by their user id (or, for clients
before MCP 2026-07-28, a hash of their session). Requests on the route are
never sent as crawler visits, 404s or response times.

## Which id

Events carry the id Laravel signs the user in with. To have mettr know your
users by another attribute (a `uid`, a `ulid`), name it:

```dotenv
METTR_USER_KEY=uid
```

Every event of the SDK's own takes it, and so do `@mettr`'s tag (where the
id can be read in the page when there is no proxy), the calls to your MCP
server and the activity log's rows. A user with nothing under it is sent
as nobody. Use the same one wherever you give mettr a user yourself:
`Mettr::event(userId: …)`, subscriptions, your billing's metadata, the
site's Staff list. Events already sent keep the id they came with.

## Staff

Define a gate and name it in `METTR_STAFF_GATE`: nothing is sent for
users it allows, from the server or through the proxy, and `@mettr`
writes no script tag for them. An app that signs in without a reload
(Inertia, Livewire's `wire:navigate`) keeps the script it loaded as a
guest until the next full load: through the proxy its events are still
left out, without it set the opt-out below for staff.

```php
Gate::define('mettr-staff', fn (User $user): bool => $user->is_admin);
```

A browser can also opt out on its own: `localStorage.mettr_ignore = "true"`.

## Badge

To say your site is measured with mettr, put this in your footer:

```blade
@mettrBadge
```

It writes "Analytics by" and mettr's logo as a plain link, in your
footer's own type and link colour (`.mettr-credit` for a rule of its own),
kept in one row by the link's `style`; under a policy that refuses inline
styles, give `.mettr-credit` `display: inline-flex; align-items: baseline;
gap: .3em` yourself. For a badge instead, name it: `@mettrBadge('outline')`, `solid`, `card`,
`chip` or `readme`, each following the visitor's light or dark setting,
or with `-light` or `-dark` for one look (`@mettrBadge('card-dark')`). A
badge is a picture from mettr: a Content Security Policy allows it with
`img-src https://mettr.app`. Every variant is shown at
https://mettr.app/docs/badge.

## Importing history

Sites using `spatie/laravel-activitylog` can send their history:

```bash
php artisan mettr:import-activity-log --dry-run
php artisan mettr:import-activity-log --skip-causer=1,2
```

Rows are sent in id order, a thousand at a time, each with its own id, so a
second run adds nothing twice. If a run stops, it prints the `--after` to
resume from. `navigation/page_view` and `navigation/view` become page views,
`error/not_found` and `error/exception` errors (an exception with its `class`
only, never its message), `auth/*` events of that name
(`register` as `signup`), and every other row an event named
`<log_name>.<description>` with the subject's type and id in its props.
`--skip-log` leaves out log names (`response_times,edge_cache,indexing` by
default: snapshots, not visits), `--timezone` says what zone `created_at`
was written in (the app's by default).

If the site already sends live, pass `--before` the time it started
(`--before="2026-11-29 20:48"`, in the log's zone), so those hours are not
counted twice.

## Privacy

mettr uses the visitor's address to find the place and to tell visitors
apart, and keeps nothing of it. Behind Cloudflare the address is the one in
`CF-Connecting-IP`, taken only from requests that came from Cloudflare's
own addresses. Messages of exceptions, request bodies and headers other
than the browser's user agent (and an error's referrer, which mettr strips
of tokens and signatures before keeping it) are never sent.

## Tests

```bash
composer install
composer test
```

## License

MIT
