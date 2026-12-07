# CLAUDE.md

The Laravel SDK of mettr (`mettr/laravel`; mettr is always written in lower
case, and was called livedash until 2026-11-28), moved out of the app repo
on 2026-11-26. Part of the mettr project folder (`~/Projects/mettr`): the
app is `../www` (read its CLAUDE.md and `docs/spec.md` for what mettr is),
the plain PHP client `../php`, the npm package `../js`. Public since
2026-11-29 (MIT, as `php` and `js`): GitHub repo `mettrhq/mettr-laravel`, on
Packagist as `mettr/laravel`, versions from `v*` tags (Packagist reads
them through its GitHub hook). Anything committed here is public.

- Runs inside customers' apps: PHP 8.3+, Laravel 12 and 13. Nothing it does
  may break or slow the host app: sending never throws, never blocks the
  response, and logs failures without the payload.
- Security as in the app: the raw IP only travels to mettr, never into
  logs; exception messages, request bodies and other headers are never sent
  (but the user agent, and the Referer with an error, for broken links);
  the proxy lets through only what a public key may send.
- The ingest contract lives in the app (`app/Ingest/EventPayload.php`): keep
  the field names, limits (30 props, 500 characters, 100 per batch, 1,000
  per import batch) and types in step with it. Subscriptions of the app's
  own billing (`Mettr::subscription()`, `POST /api/v1/subscriptions`)
  follow `app/Revenue/SubscriptionPayload.php`, 100 per request.

## Working with the user

Same rules as the app: reply in Russian; code, docs and commits in
English; never `git push`; commit on `main` without asking after each
logical block, Conventional Commits, no Claude attribution; Edit tool for
edits.

## Gates

`composer test`: Pun (`pun.toml`, PHP 8.3 rules), Pest with 100% line
coverage (pcov over `src`) and 100% type coverage. CI runs it on PHP 8.3
and 8.5.
