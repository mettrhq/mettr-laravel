<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mettr\Laravel\Http\Controllers\ScriptController;

it('serves mettr\'s script from the app\'s own domain, kept for an hour', function (): void {
    Http::fake(['mettr.test/script.js' => Http::response('/* tracker */')]);

    $this->get('/_live/script.js')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/javascript; charset=utf-8')
        ->assertHeader('Cache-Control', 'max-age=3600, public')
        ->assertContent('/* tracker */')
        ->assertCookieMissing('laravel_session');

    $this->get('/_live/script.js')->assertContent('/* tracker */');

    Http::assertSentCount(1);
    expect(Cache::get(ScriptController::CACHE_KEY))->toBe('/* tracker */');
});

it('serves a placeholder for a minute while mettr is out of reach', function (Closure $response): void {
    Http::fake(['mettr.test/script.js' => $response]);

    $this->get('/_live/script.js')
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=60, public')
        ->assertContent('/* mettr is unavailable */');

    expect(Cache::has(ScriptController::CACHE_KEY))->toBeFalse();
})->with([
    'an error' => [fn (): Closure => fn () => Http::response(status: 502)],
    'no answer' => [fn (): Closure => fn () => throw new ConnectionException('timed out')],
]);
