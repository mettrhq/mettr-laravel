# CLAUDE.md

The Laravel SDK of livedash (`livedash/laravel`), moved out of the app repo
(`~/Projects/livedash/www`, read its CLAUDE.md and `docs/spec.md` for what
livedash is) on 2026-11-26 so the user's sites can install it through a
Composer `vcs` repository.

- Runs inside customers' apps: PHP 8.3+, Laravel 12 and 13. Nothing it does
  may break or slow the host app: sending never throws, never blocks the
  response, and logs failures without the payload.
- Security as in the app: the raw IP only travels to livedash, never into
  logs; exception messages, request bodies and other headers are never sent;
  the proxy lets through only what a public key may send.
- The ingest contract lives in the app (`app/Ingest/EventPayload.php`): keep
  the field names, limits (30 props, 500 characters, 100 per batch, 1,000
  per import batch) and types in step with it.

## Working with the user

Same rules as the app: reply in Russian; code, docs and commits in
English; never `git push`; commit on `main` without asking after each
logical block, Conventional Commits, no Claude attribution; Edit tool for
edits.

## Gates

`composer test`: Pun (`pun.toml`, PHP 8.3 rules), Pest with 100% line
coverage (pcov over `src`) and 100% type coverage. CI runs it on PHP 8.3
and 8.5.
