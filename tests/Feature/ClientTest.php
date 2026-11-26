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
use Livedash\Laravel\Client;
use Livedash\Laravel\Facades\Live;
use Livedash\Laravel\Jobs\SendEvents;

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

    Live::event('upgrade', ['plan' => 'pro']);

    expect(Live::pending())->toBe([[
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

it('takes a user id given for the event over the signed-in one', function (): void {
    Auth::setUser($this->user(7));

    client()->event('signup', [], '9');

    expect(client()->pending()[0]['user_id'])->toBe('9');
});

it('records nothing while off or without a secret key', function (string $key, mixed $value): void {
    config(['livedash.'.$key => $value]);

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
    config(['livedash.staff_gate' => 'staff']);

    Auth::setUser($this->user(1));
    client()->event('upgrade');

    expect(client()->pending())->toBe([]);

    Auth::setUser($this->user(2));
    client()->event('upgrade');

    expect(client()->pending())->toHaveCount(1)
        ->and(client()->isStaff())->toBeFalse();
});

it('treats a guest as not staff', function (): void {
    config(['livedash.staff_gate' => 'staff']);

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
    Http::fake(['livedash.test/*' => Http::response(['accepted' => 1], 202)]);

    foreach (range(1, 150) as $index) {
        client()->event('tick', ['n' => $index]);
    }

    Http::assertNothingSent();

    app()->terminate();

    expect(client()->pending())->toBe([]);
    Http::assertSentCount(2);
    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://livedash.test/api/v1/events'
        && $request->hasHeader('Authorization', 'Bearer sk_secret')
        && count($request['events']) === 100);

    // Collecting again schedules another send.
    client()->event('tick');
    app()->terminate();

    Http::assertSentCount(3);
});

it('hands the batches to a queue when one is set', function (): void {
    Bus::fake();
    config(['livedash.queue' => 'redis']);

    client()->event('upgrade');
    client()->flush();

    Bus::assertDispatched(SendEvents::class, fn (SendEvents $job): bool => $job->connection === 'redis' && count($job->events) === 1);
});

it('logs a refused batch without its payload, and never throws', function (): void {
    Http::fake(['livedash.test/*' => Http::response(['message' => 'The type is not valid.'], 422)]);
    Log::spy();

    expect(client()->send([['type' => 'event', 'name' => 'secret thing']]))->toBeFalse();

    Log::shouldHaveReceived('warning')->once()->with('livedash refused a batch', ['status' => 422, 'message' => 'The type is not valid.']);
});

it('logs livedash being out of reach', function (): void {
    Http::fake(fn () => throw new ConnectionException('timed out'));
    Log::spy();

    expect(client()->send([['type' => 'event', 'name' => 'x']]))->toBeFalse();

    Log::shouldHaveReceived('warning')->once()->with('livedash could not be reached', ['error' => ConnectionException::class]);
});

it('sends nothing without events or a secret key', function (): void {
    Http::fake();

    expect(client()->send([]))->toBeFalse();

    config(['livedash.secret_key' => null]);

    expect(client()->send([['type' => 'event', 'name' => 'x']]))->toBeFalse();
    Http::assertNothingSent();
});
