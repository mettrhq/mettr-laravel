<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Mettr\Laravel\Client;
use Mettr\Laravel\Http\Controllers\EventsController;

beforeEach(function (): void {
    Http::fake(['mettr.test/*' => Http::response(['accepted' => 1], 202)]);
});

it('passes a page view on with the secret key and the visitor\'s address', function (): void {
    $this->beacon((string) json_encode([
        'key' => 'pk_public',
        'type' => 'pageview',
        'url' => 'https://shop.test/pricing',
        'referrer' => 'https://google.com/',
    ]))->assertStatus(202)->assertExactJson(['accepted' => 1]);

    Http::assertSent(fn (HttpRequest $request): bool => $request->hasHeader('Authorization', 'Bearer sk_secret')
        && $request['events'] === [[
            'type' => 'pageview',
            'url' => 'https://shop.test/pricing',
            'referrer' => 'https://google.com/',
            'ip' => '203.0.113.9',
            'user_agent' => 'Mozilla/5.0',
        ]]);
});

it('lets only what a browser may say through', function (): void {
    $this->beacon((string) json_encode([
        'key' => 'pk_public',
        'events' => [
            ['type' => 'event', 'name' => 'cta', 'props' => ['place' => 'hero'], 'automated' => true, 'ts' => '2020-01-01T00:00:00Z', 'user_id' => 'admin', 'ip' => '10.0.0.1', 'revenue' => ['amount' => 1]],
            ['type' => 'revenue', 'name' => 'sale'],
            ['type' => 'error', 'name' => 'js_error', 'url' => 'https://shop.test/pricing', 'props' => ['message' => 'x is not defined', 'class' => 'ReferenceError', 'file' => 'https://shop.test/app.js', 'line' => 12, 'column' => 7]],
            'not an event',
            ['type' => 'engagement', 'url' => 'https://shop.test/pricing', 'props' => ['scroll' => 80, 'ms' => 42000]],
            ['type' => 'vital', 'url' => 'https://shop.test/pricing', 'props' => ['lcp' => 2140, 'cls' => 0.05]],
            ['type' => 'presence', 'name' => 'leave'],
        ],
    ]))->assertStatus(202)->assertExactJson(['accepted' => 5]);

    Http::assertSent(fn (HttpRequest $request): bool => $request['events'] === [
        ['type' => 'event', 'name' => 'cta', 'props' => ['place' => 'hero'], 'automated' => true, 'ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0'],
        ['type' => 'error', 'name' => 'js_error', 'url' => 'https://shop.test/pricing', 'props' => ['message' => 'x is not defined', 'class' => 'ReferenceError', 'file' => 'https://shop.test/app.js', 'line' => 12, 'column' => 7], 'ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0'],
        ['type' => 'engagement', 'url' => 'https://shop.test/pricing', 'props' => ['scroll' => 80, 'ms' => 42000], 'ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0'],
        ['type' => 'vital', 'url' => 'https://shop.test/pricing', 'props' => ['lcp' => 2140, 'cls' => 0.05], 'ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0'],
        ['type' => 'presence', 'name' => 'leave', 'ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0'],
    ]);
});

it('takes at most 20 events from one request', function (): void {
    $events = array_fill(0, 30, ['type' => 'event', 'name' => 'tick']);

    $this->beacon((string) json_encode(['key' => 'pk_public', 'events' => $events]))
        ->assertExactJson(['accepted' => EventsController::MAX_EVENTS]);
});

it('refuses another site\'s key and a body that is not JSON', function (string $body): void {
    $this->beacon($body)->assertForbidden();

    Http::assertNothingSent();
})->with([
    'wrong key' => [(string) json_encode(['key' => 'pk_other', 'type' => 'pageview', 'url' => 'https://x.test/'])],
    'no key' => [(string) json_encode(['type' => 'pageview', 'url' => 'https://x.test/'])],
    'not JSON' => ['hello'],
]);

it('refuses everything while the app has no public key', function (): void {
    config(['mettr.public_key' => null]);

    $this->beacon((string) json_encode(['type' => 'pageview', 'url' => 'https://x.test/']))->assertForbidden();
});

it('refuses a body over 64 KB', function (): void {
    $this->beacon((string) json_encode(['key' => 'pk_public', 'type' => 'event', 'name' => str_repeat('x', 70_000)]))
        ->assertStatus(413);

    Http::assertNothingSent();
});

it('carries the signed-in user, and sends nothing for staff', function (): void {
    Gate::define('staff', fn (Authenticatable $user): bool => $user->getAuthIdentifier() === 1);
    config(['mettr.staff_gate' => 'staff']);
    $body = (string) json_encode(['key' => 'pk_public', 'type' => 'pageview', 'url' => 'https://shop.test/']);

    $this->actingAs($this->user(5));
    $this->beacon($body)->assertStatus(202);

    Http::assertSent(fn (HttpRequest $request): bool => $request['events'][0]['user_id'] === '5');

    $this->actingAs($this->user(1));
    resolve(Client::class)->flush();
    $this->beacon($body)->assertStatus(202);

    Http::assertSentCount(1);
});

it('needs no CSRF token, keeps the session and is rate limited', function (): void {
    $route = Route::getRoutes()->getByName('mettr.events');

    expect($route?->excludedMiddleware())->toContain(ValidateCsrfToken::class)
        ->and($route?->middleware())->toBe(['web', 'throttle:300,1']);
});
