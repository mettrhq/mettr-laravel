<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    fakeLivedash();

    Route::get('/pricing', fn (): string => 'ok')->name('pricing');
    Route::get('/posts/{post}', fn (): string => 'ok');
    Route::get('/gone', fn () => abort(404));
});

it('records a 404, for a dead route and for a URL no route matches', function (string $url): void {
    $this->get($url)->assertNotFound();

    expect(sentEvents())->toHaveCount(1)
        ->and(sentEvents()[0])->toMatchArray(['type' => 'error', 'name' => '404', 'url' => 'http://localhost'.$url]);
})->with(['/gone', '/wp-login.php']);

it('records no 404 when told not to', function (): void {
    config(['livedash.track.not_found' => false]);

    $this->get('/wp-login.php')->assertNotFound();

    expect(sentEvents())->toBe([]);
});

it('sends the response time of a sample of requests', function (string $url, string $route, int $status): void {
    config(['livedash.response_time_sample' => 1.0]);

    $this->get($url);

    $event = collect(sentEvents())->firstWhere('name', 'response_time');

    expect($event['props'] ?? null)->toMatchArray(['route' => $route, 'status' => $status])
        ->and($event['props']['ms'] ?? null)->toBeInt();
})->with([
    'named' => ['/pricing', 'pricing', 200],
    'unnamed' => ['/posts/1', 'posts/{post}', 200],
    'no route' => ['/wp-login.php', '(none)', 404],
]);

it('leaves its own proxy path alone', function (): void {
    config(['livedash.response_time_sample' => 1.0]);

    $this->call('POST', '/_live/events', content: 'nope')->assertForbidden();

    expect(sentEvents())->toBe([]);
});
