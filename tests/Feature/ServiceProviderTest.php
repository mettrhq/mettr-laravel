<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Mettr\Laravel\Client;
use Mettr\Laravel\Exceptions\DeliveryFailed;
use Mettr\Laravel\Jobs\SendEvents;
use Mettr\Laravel\MettrServiceProvider;
use Mockery\MockInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * @return list<array<string, mixed>>
 */
function pending(): array
{
    return resolve(Client::class)->pending();
}

function queueJob(string $class): Job
{
    /** @var Job&MockInterface $job */
    $job = Mockery::mock(Job::class);
    $job->allows('resolveName')->andReturn($class);
    $job->allows('getQueue')->andReturn('emails');

    return $job;
}

describe('@mettr', function (): void {
    it('writes the script tag through the app\'s own path', function (): void {
        expect(Blade::render('@mettr'))
            ->toBe('<script defer data-key="pk_public" data-api="/_live/events" src="/_live/script.js"></script>');
    });

    it('points at mettr itself without a proxy path, escaping the key', function (): void {
        config(['mettr.proxy_path' => null, 'mettr.public_key' => 'pk_"x']);

        expect(MettrServiceProvider::scriptTag())
            ->toBe('<script defer data-key="pk_&quot;x" src="https://mettr.test/script.js"></script>');
    });

    it('names the user signed in on the tag without a proxy, signed with the secret key', function (): void {
        config(['mettr.proxy_path' => null, 'mettr.secret_key' => 'sk_test']);
        $this->actingAs($this->user(4821));

        // The app's App\Ingest\Identity::signWithSecret('sk_test', '4821').
        expect(MettrServiceProvider::scriptTag())
            ->toBe('<script defer data-key="pk_public" data-user="4821" data-user-sig="f55ba96658adf7260a0e16c6ab437b3e6a3521d1ba32ede1ea39bf32fceb2d33" src="https://mettr.test/script.js"></script>');
    });

    it('names nobody through the proxy, or without a secret key', function (): void {
        $this->actingAs($this->user(4821));

        expect(MettrServiceProvider::scriptTag())->not->toContain('data-user');

        config(['mettr.proxy_path' => null, 'mettr.secret_key' => null]);
        expect(MettrServiceProvider::scriptTag())->not->toContain('data-user');
    });

    it('writes nothing for staff by the gate, with the proxy or without', function (): void {
        Gate::define('staff', fn (Authenticatable $user): bool => $user->getAuthIdentifier() === 1);
        config(['mettr.staff_gate' => 'staff']);

        $this->actingAs($this->user(1));
        expect(MettrServiceProvider::scriptTag())->toBe('');

        config(['mettr.proxy_path' => null]);
        expect(MettrServiceProvider::scriptTag())->toBe('');

        $this->actingAs($this->user(2));
        expect(MettrServiceProvider::scriptTag())->toContain('data-key="pk_public"');
    });

    it('writes nothing while off or without a public key', function (string $key, mixed $value): void {
        config(['mettr.'.$key => $value]);

        expect(MettrServiceProvider::scriptTag())->toBe('');
    })->with([
        'off' => ['enabled', false],
        'no key' => ['public_key', null],
        'empty key' => ['public_key', ''],
    ]);
});

it('registers no proxy routes without a proxy path', function (): void {
    config(['mettr.proxy_path' => null]);
    Route::setRoutes(new RouteCollection);

    (new MettrServiceProvider(app()))->boot();

    expect(Route::has('mettr.events'))->toBeFalse()
        ->and(Route::has('mettr.script'))->toBeFalse();
});

it('records sign-ins and sign-ups with the user', function (): void {
    event(new Login('web', $this->user(5), false));
    event(new Registered($this->user(6)));

    expect(pending())->toHaveCount(2)
        ->and(pending()[0])->toMatchArray(['type' => 'event', 'name' => 'login', 'user_id' => '5'])
        ->and(pending()[1])->toMatchArray(['type' => 'event', 'name' => 'signup', 'user_id' => '6']);
});

it('records no sign-ins or sign-ups when told not to', function (): void {
    config(['mettr.track.logins' => false, 'mettr.track.signups' => false]);

    event(new Login('web', $this->user(5), false));
    event(new Registered($this->user(6)));

    expect(pending())->toBe([]);
});

it('takes no user whose id is not a value', function (): void {
    event(new Login('web', $this->user(['a']), false));

    expect(pending()[0])->not->toHaveKey('user_id');
});

it('records a failed job and sends it when the job ends', function (): void {
    fakeMettr();

    event(new JobFailed('redis', queueJob('App\\Jobs\\SendInvoice'), new RuntimeException('secret detail')));

    expect(sentEvents())->toHaveCount(1)
        ->and(sentEvents()[0])->toMatchArray([
            'type' => 'event',
            'name' => 'job_failed',
            'props' => ['job' => 'App\\Jobs\\SendInvoice', 'queue' => 'emails', 'exception' => RuntimeException::class],
        ]);
});

it('never reports its own failed batch, nor failed jobs when told not to', function (): void {
    event(new JobFailed('redis', queueJob(SendEvents::class), DeliveryFailed::batch()));

    config(['mettr.track.failed_jobs' => false]);
    event(new JobFailed('redis', queueJob('App\\Jobs\\SendInvoice'), new RuntimeException));

    expect(pending())->toBe([]);
});

it('sends what a job or a command recorded when it ends', function (): void {
    fakeMettr();

    resolve(Client::class)->event('one');
    event(new JobProcessed('redis', queueJob('App\\Jobs\\SendInvoice')));
    resolve(Client::class)->event('two');
    event(new CommandFinished('app:sync', new ArrayInput([]), new NullOutput, 0));

    expect(array_column(sentEvents(), 'name'))->toBe(['one', 'two']);
});

it('records a reported exception by its class, never its message', function (): void {
    report(new RuntimeException('card 4242 declined'));

    expect(pending())->toHaveCount(1)
        ->and(pending()[0])->toMatchArray(['type' => 'error', 'name' => 'exception', 'props' => ['class' => RuntimeException::class]])
        ->and((string) json_encode(pending()))->not->toContain('4242');
});

it('reports neither its own delivery failures nor exceptions when told not to', function (): void {
    report(DeliveryFailed::batch());

    config(['mettr.track.exceptions' => false]);
    report(new RuntimeException('x'));

    expect(pending())->toBe([]);
});

it('leaves an exception handler of its own kind alone', function (): void {
    $handler = Mockery::mock(ExceptionHandler::class);
    app()->bind(ExceptionHandler::class, fn () => $handler);

    expect(resolve(ExceptionHandler::class))->toBe($handler);
});

it('publishes its config', function (): void {
    expect(MettrServiceProvider::pathsToPublish(MettrServiceProvider::class, 'mettr-config'))
        ->toHaveCount(1);
});
