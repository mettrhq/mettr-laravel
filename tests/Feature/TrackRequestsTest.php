<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    fakeMettr();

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
    config(['mettr.track.not_found' => false]);

    $this->get('/wp-login.php')->assertNotFound();

    expect(sentEvents())->toBe([]);
});

it('sends the response time of a sample of requests', function (string $url, string $route, int $status): void {
    config(['mettr.response_time_sample' => 1.0]);

    $this->get($url);

    $event = collect(sentEvents())->firstWhere('name', 'response_time');

    expect($event['props'] ?? null)->toMatchArray(['route' => $route, 'status' => $status])
        ->and($event['props']['ms'] ?? null)->toBeInt();
})->with([
    'named' => ['/pricing', 'pricing', 200],
    'unnamed' => ['/posts/1', 'posts/{post}', 200],
    'no route' => ['/wp-login.php', '(none)', 404],
]);

it('times a page\'s own request at its own address, not the page\'s', function (): void {
    config(['mettr.response_time_sample' => 1.0]);
    Route::post('/like', fn (): string => 'ok');

    $this->post('/like', [], ['Referer' => 'http://localhost/pricing']);

    expect(collect(sentEvents())->firstWhere('name', 'response_time')['url'] ?? null)->toBe('http://localhost/like');
});

it('sends a crawler\'s request as a crawl, with its status and no 404 beside it', function (string $url, int $status): void {
    $this->get($url, ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']);

    expect(sentEvents())->toHaveCount(1)
        ->and(sentEvents()[0])->toMatchArray([
            'type' => 'crawl',
            'url' => 'http://localhost'.$url,
            'user_agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'props' => ['status' => $status],
        ])
        ->and(sentEvents()[0])->not->toHaveKey('user_id');
})->with([
    'a page' => ['/pricing', 200],
    'a dead link' => ['/gone', 404],
]);

it('sends a crawl as nobody\'s, even when someone is signed in', function (): void {
    $this->actingAs($this->user(7));

    $this->get('/pricing', ['User-Agent' => 'GPTBot/1.2']);

    expect(sentEvents()[0])->toMatchArray(['type' => 'crawl'])
        ->and(sentEvents()[0])->not->toHaveKey('user_id');
});

it('takes a feed reader or a monitor for a crawler, never a person on a Cubot phone', function (string $agent, bool $crawler): void {
    $this->get('/pricing', ['User-Agent' => $agent]);

    expect(array_column(sentEvents(), 'type'))->toBe($crawler ? ['crawl'] : []);
})->with([
    'a feed reader' => ['Feedly/1.0 (+http://www.feedly.com/fetcher.html; 3 subscribers)', true],
    'a monitor' => ['Datadog Agent/7.50', true],
    'an assistant fetching for a person' => ['Mozilla/5.0 (compatible; Amzn-User/0.1)', true],
    'a Cubot phone' => ['Mozilla/5.0 (Linux; Android 13; CUBOT KINGKONG 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36', false],
]);

it('sends no crawls when told not to, and treats a person as before', function (): void {
    config(['mettr.track.crawlers' => false]);

    $this->get('/gone', ['User-Agent' => 'Googlebot/2.1'])->assertNotFound();
    $this->get('/pricing', ['User-Agent' => 'Mozilla/5.0 (Macintosh) Chrome/141.0'])->assertOk();

    expect(array_column(sentEvents(), 'type'))->toBe(['error']);
});

it('sends nothing for the health check', function (): void {
    config(['mettr.response_time_sample' => 1.0]);
    Route::get('/up', fn (): string => 'ok');

    $this->get('/up', ['User-Agent' => 'Wget/1.21'])->assertOk();

    expect(sentEvents())->toBe([]);
});

it('leaves its own proxy path alone', function (): void {
    config(['mettr.response_time_sample' => 1.0]);

    $this->call('POST', '/_live/events', content: 'nope')->assertForbidden();

    expect(sentEvents())->toBe([]);
});
