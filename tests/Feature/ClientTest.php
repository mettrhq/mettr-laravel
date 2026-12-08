<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mettr\Laravel\Client;
use Mettr\Laravel\Facades\Mettr;
use Mettr\Laravel\Jobs\SendEvents;
use Mettr\Laravel\Jobs\SendSubscriptions;

function client(): Client
{
    return resolve(Client::class);
}

function visitRequest(): void
{
    app()->instance('request', Request::create('https://shop.test/cart?step=2', server: [
        'REMOTE_ADDR' => '203.0.113.9',
        'HTTP_USER_AGENT' => 'Mozilla/5.0',
    ]));
}

it('records an event with what the request knows of the visitor', function (): void {
    visitRequest();
    Auth::setUser($this->user(7));

    Mettr::event('upgrade', ['plan' => 'pro']);

    expect(Mettr::pending())->toBe([[
        'type' => 'event',
        'name' => 'upgrade',
        'props' => ['plan' => 'pro'],
        'url' => 'https://shop.test/cart?step=2',
        'ip' => '203.0.113.9',
        'user_agent' => 'Mozilla/5.0',
        'user_id' => '7',
    ]]);
});

it('keeps an event\'s own address, even none, and drops empty props', function (): void {
    visitRequest();

    client()->record(['type' => 'presence', 'name' => 'leave', 'url' => null, 'props' => []]);
    client()->error('404');

    expect(client()->pending())->toBe([
        ['type' => 'presence', 'name' => 'leave', 'ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0'],
        ['type' => 'error', 'name' => '404', 'url' => 'https://shop.test/cart?step=2', 'ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0'],
    ]);
});

it('sends an error with the page the visitor came from, and nothing else with one', function (): void {
    app()->instance('request', Request::create('https://shop.test/gone', server: [
        'REMOTE_ADDR' => '203.0.113.9',
        'HTTP_REFERER' => 'https://shop.test/docs',
    ]));

    client()->error('404');
    client()->error('exception', ['class' => 'RuntimeException']);
    client()->event('signup');
    client()->record(['type' => 'error', 'name' => '404', 'referrer' => null]);

    expect(array_map(static fn (array $event): ?string => $event['referrer'] ?? null, client()->pending()))
        ->toBe(['https://shop.test/docs', 'https://shop.test/docs', null, null]);
});

it('sends no referrer that is empty or longer than mettr takes', function (string $referer): void {
    app()->instance('request', Request::create('https://shop.test/gone', server: ['HTTP_REFERER' => $referer]));

    client()->error('404');

    expect(client()->pending()[0])->not->toHaveKey('referrer');
})->with([
    'empty' => [''],
    'too long' => ['https://shop.test/?q='.str_repeat('a', Client::MAX_REFERRER)],
]);

it('puts an event made by a page\'s own request on that page, when the page is this site\'s', function (string $method, ?string $referer, string $page): void {
    app()->instance('request', Request::create('https://shop.test/livewire/update', $method, server: array_filter([
        'HTTP_REFERER' => $referer,
    ])));

    client()->event('like');
    client()->error('exception', ['class' => 'RuntimeException']);

    expect(client()->pending()[0]['url'])->toBe($page)
        // An error stays where it happened.
        ->and(client()->pending()[1]['url'])->toBe('https://shop.test/livewire/update');
})->with([
    'a Livewire action' => ['POST', 'https://shop.test/wallpapers/42', 'https://shop.test/wallpapers/42'],
    'the host in any case' => ['PUT', 'https://SHOP.test/collections', 'https://SHOP.test/collections'],
    'another site\'s page' => ['POST', 'https://elsewhere.test/form', 'https://shop.test/livewire/update'],
    'no Referer' => ['POST', null, 'https://shop.test/livewire/update'],
    'a Referer longer than mettr takes' => ['POST', 'https://shop.test/?q='.str_repeat('a', Client::MAX_REFERRER), 'https://shop.test/livewire/update'],
    'a GET, its own page' => ['GET', 'https://shop.test/wallpapers/42', 'https://shop.test/livewire/update'],
]);

it('takes the page given for the event over the request\'s', function (): void {
    app()->instance('request', Request::create('https://shop.test/livewire/update', 'POST', server: ['HTTP_REFERER' => 'https://shop.test/a']));

    Mettr::event('like', [], null, 'https://shop.test/b');

    expect(Mettr::pending()[0]['url'])->toBe('https://shop.test/b');
});

it('takes a user id given for the event over the signed-in one', function (): void {
    Auth::setUser($this->user(7));

    client()->event('signup', [], '9');

    expect(client()->pending()[0]['user_id'])->toBe('9');
});

it('records nothing while off or without a secret key', function (string $key, mixed $value): void {
    config(['mettr.'.$key => $value]);

    client()->event('upgrade');

    expect(client()->pending())->toBe([])
        ->and(client()->enabled())->toBeFalse();
})->with([
    'disabled' => ['enabled', false],
    'no secret' => ['secret_key', null],
    'empty secret' => ['secret_key', ''],
]);

it('records nothing for staff by the configured gate', function (): void {
    Gate::define('staff', fn (Authenticatable $user): bool => $user->getAuthIdentifier() === 1);
    config(['mettr.staff_gate' => 'staff']);

    Auth::setUser($this->user(1));
    client()->event('upgrade');

    expect(client()->pending())->toBe([]);

    Auth::setUser($this->user(2));
    client()->event('upgrade');

    expect(client()->pending())->toHaveCount(1)
        ->and(client()->isStaff())->toBeFalse();
});

it('records nothing during a request mettr.ignore names, not even the app\'s own event', function (): void {
    config(['mettr.ignore' => ['up', 'live/*']]);
    app()->instance('request', Request::create('https://shop.test/live/abc/panel'));

    Mettr::event('login');
    Mettr::error('exception', ['class' => RuntimeException::class]);

    expect(Mettr::pending())->toBe([]);

    // Other requests, and work with no request at all, still record.
    visitRequest();
    Mettr::event('login');

    expect(Mettr::pending())->toHaveCount(1);
});

it('still sends subscriptions during an ignored request', function (): void {
    Http::fake(['mettr.test/*' => Http::response(['accepted' => 1])]);
    config(['mettr.ignore' => ['paddle/webhook']]);
    app()->instance('request', Request::create('https://shop.test/paddle/webhook', 'POST'));

    Mettr::subscription('sub_1', 'active', 19, 'USD');
    app()->terminate();

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://mettr.test/api/v1/subscriptions');
});

it('ignores nothing with an empty list', function (): void {
    config(['mettr.ignore' => []]);

    expect(Client::ignores(Request::create('https://shop.test/up')))->toBeFalse();
});

it('treats a guest as not staff', function (): void {
    config(['mettr.staff_gate' => 'staff']);

    expect(client()->isStaff())->toBeFalse();
});

it('has no user when the auth manager is missing, odd or the id is not a value', function (): void {
    app()->bind('auth', fn () => throw new RuntimeException('no auth'));

    expect(client()->userId())->toBeNull();

    app()->bind('auth', fn (): object => new class
    {
        public function user(): stdClass
        {
            return new stdClass;
        }
    });

    expect(client()->userId())->toBeNull();

    $user = $this->user(['a']);
    app()->bind('auth', fn (): object => new readonly class($user)
    {
        public function __construct(private Authenticatable $user) {}

        public function user(): Authenticatable
        {
            return $this->user;
        }
    });

    expect(client()->userId())->toBeNull();
});

it('leaves out the request in a console command', function (): void {
    visitRequest();
    app()['env'] = 'production';

    client()->event('imported');

    app()['env'] = 'testing';

    expect(client()->pending()[0])->not->toHaveKeys(['url', 'ip', 'user_agent']);
});

it('sends what it collected once the response has gone, in batches of 100', function (): void {
    Http::fake(['mettr.test/*' => Http::response(['accepted' => 1], 202)]);

    foreach (range(1, 150) as $index) {
        client()->event('tick', ['n' => $index]);
    }

    Http::assertNothingSent();

    app()->terminate();

    expect(client()->pending())->toBe([]);
    Http::assertSentCount(2);
    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://mettr.test/api/v1/events'
        && $request->hasHeader('Authorization', 'Bearer sk_secret')
        && count($request['events']) === 100);

    // Collecting again schedules another send.
    client()->event('tick');
    app()->terminate();

    Http::assertSentCount(3);
});

it('hands the batches to a queue when one is set', function (): void {
    Bus::fake();
    config(['mettr.queue' => 'redis']);

    client()->event('upgrade');
    client()->flush();

    Bus::assertDispatched(SendEvents::class, fn (SendEvents $job): bool => $job->connection === 'redis' && count($job->events) === 1);
});

it('logs a refused batch without its payload, and never throws', function (): void {
    Http::fake(['mettr.test/*' => Http::response(['message' => 'The type is not valid.'], 422)]);
    Log::spy();

    expect(client()->send([['type' => 'event', 'name' => 'secret thing']]))->toBeFalse();

    Log::shouldHaveReceived('warning')->once()->with('mettr refused a batch', ['status' => 422, 'message' => 'The type is not valid.']);
});

it('logs mettr being out of reach', function (): void {
    Http::fake(fn () => throw new ConnectionException('timed out'));
    Log::spy();

    expect(client()->send([['type' => 'event', 'name' => 'x']]))->toBeFalse();

    Log::shouldHaveReceived('warning')->once()->with('mettr could not be reached', ['error' => ConnectionException::class]);
});

it('sends nothing without events or a secret key', function (): void {
    Http::fake();

    expect(client()->send([]))->toBeFalse();

    config(['mettr.secret_key' => null]);

    expect(client()->send([['type' => 'event', 'name' => 'x']]))->toBeFalse();
    Http::assertNothingSent();
});

it('sends a subscription of the app\'s own billing after the response, its moments in UTC', function (): void {
    Http::fake(['mettr.test/*' => Http::response(['accepted' => 1])]);

    Mettr::subscription(
        'sub_1',
        'canceled',
        19.9,
        'EUR',
        interval: 'year',
        intervalCount: 2,
        userId: '42',
        plan: 'Pro',
        startedAt: new DateTimeImmutable('2026-09-01 12:00', new DateTimeZone('Europe/Kyiv')),
        canceledAt: new DateTime('2026-11-20T00:00:00Z'),
        changedAt: new DateTimeImmutable('2026-11-20T00:00:00Z'),
    );
    client()->subscription('sub_2', 'active', 9, 'USD');

    Http::assertNothingSent();

    app()->terminate();

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://mettr.test/api/v1/subscriptions'
        && $request->hasHeader('Authorization', 'Bearer sk_secret')
        && $request->data() === ['subscriptions' => [
            [
                'id' => 'sub_1',
                'status' => 'canceled',
                'amount' => 19.9,
                'currency' => 'EUR',
                'interval' => 'year',
                'interval_count' => 2,
                'user_id' => '42',
                'plan' => 'Pro',
                'started_at' => '2026-09-01T09:00:00Z',
                'canceled_at' => '2026-11-20T00:00:00Z',
                'changed_at' => '2026-11-20T00:00:00Z',
            ],
            ['id' => 'sub_2', 'status' => 'active', 'amount' => 9, 'currency' => 'USD', 'interval' => 'month', 'interval_count' => 1],
        ]]);
});

it('sends many subscriptions in batches of 100, staff or not', function (): void {
    Http::fake(['mettr.test/*' => Http::response(['accepted' => 1])]);
    Gate::define('staff', fn (): bool => true);
    config(['mettr.staff_gate' => 'staff']);
    Auth::setUser($this->user(1));

    client()->subscriptions(array_map(fn (int $i): array => ['id' => 's'.$i, 'status' => 'active', 'amount' => 1, 'currency' => 'USD', 'interval' => 'month'], range(1, 150)));
    client()->flush();

    Http::assertSentCount(2);
    Http::assertSent(fn (HttpRequest $request): bool => count($request['subscriptions']) === 50);
});

it('hands subscriptions to a queue when one is set', function (): void {
    Bus::fake();
    config(['mettr.queue' => 'redis']);

    client()->subscription('sub_1', 'active', 9, 'USD');
    client()->flush();

    Bus::assertDispatched(SendSubscriptions::class, fn (SendSubscriptions $job): bool => $job->connection === 'redis' && count($job->subscriptions) === 1);
    Bus::assertNotDispatched(SendEvents::class);
});

it('keeps no subscriptions while off', function (): void {
    Http::fake();
    config(['mettr.enabled' => false]);

    client()->subscription('sub_1', 'active', 9, 'USD');
    config(['mettr.enabled' => true]);
    client()->flush();

    Http::assertNothingSent();
});

it('answers false for subscriptions when the site\'s revenue comes from Stripe or Paddle', function (): void {
    Http::fake(['mettr.test/*' => Http::response(['message' => 'This site\'s revenue comes from Stripe.'], 409)]);
    Log::spy();

    expect(client()->sendSubscriptions([['id' => 'sub_1']]))->toBeFalse();

    Log::shouldHaveReceived('warning')->once()->with('mettr refused a batch', ['status' => 409, 'message' => 'This site\'s revenue comes from Stripe.']);
});
