<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Livedash\Laravel\Client;
use Livedash\Laravel\Exceptions\DeliveryFailed;
use Livedash\Laravel\Jobs\SendEvents;
use Livedash\Laravel\LivedashServiceProvider;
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

describe('@livedash', function (): void {
    it('writes the script tag through the app\'s own path', function (): void {
        expect(Blade::render('@livedash'))
            ->toBe('<script defer data-key="pk_public" data-api="/_live/events" src="/_live/script.js"></script>');
    });

    it('points at livedash itself without a proxy path, escaping the key', function (): void {
        config(['livedash.proxy_path' => null, 'livedash.public_key' => 'pk_"x']);

        expect(LivedashServiceProvider::scriptTag())
            ->toBe('<script defer data-key="pk_&quot;x" src="https://livedash.test/script.js"></script>');
    });

    it('writes nothing while off or without a public key', function (string $key, mixed $value): void {
        config(['livedash.'.$key => $value]);

        expect(LivedashServiceProvider::scriptTag())->toBe('');
    })->with([
        'off' => ['enabled', false],
        'no key' => ['public_key', null],
        'empty key' => ['public_key', ''],
    ]);
});

it('registers no proxy routes without a proxy path', function (): void {
    config(['livedash.proxy_path' => null]);
    Route::setRoutes(new RouteCollection);

    (new LivedashServiceProvider(app()))->boot();

    expect(Route::has('livedash.events'))->toBeFalse()
        ->and(Route::has('livedash.script'))->toBeFalse();
});

it('records sign-ins and sign-ups with the user', function (): void {
    event(new Login('web', $this->user(5), false));
    event(new Registered($this->user(6)));

    expect(pending())->toHaveCount(2)
        ->and(pending()[0])->toMatchArray(['type' => 'event', 'name' => 'login', 'user_id' => '5'])
        ->and(pending()[1])->toMatchArray(['type' => 'event', 'name' => 'signup', 'user_id' => '6']);
});

it('records no sign-ins or sign-ups when told not to', function (): void {
    config(['livedash.track.logins' => false, 'livedash.track.signups' => false]);

    event(new Login('web', $this->user(5), false));
    event(new Registered($this->user(6)));

    expect(pending())->toBe([]);
});

it('takes no user whose id is not a value', function (): void {
    event(new Login('web', $this->user(['a']), false));

    expect(pending()[0])->not->toHaveKey('user_id');
});

it('records a failed job and sends it when the job ends', function (): void {
    fakeLivedash();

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

    config(['livedash.track.failed_jobs' => false]);
    event(new JobFailed('redis', queueJob('App\\Jobs\\SendInvoice'), new RuntimeException));

    expect(pending())->toBe([]);
});

it('sends what a job or a command recorded when it ends', function (): void {
    fakeLivedash();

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

    config(['livedash.track.exceptions' => false]);
    report(new RuntimeException('x'));

    expect(pending())->toBe([]);
});

it('leaves an exception handler of its own kind alone', function (): void {
    $handler = Mockery::mock(ExceptionHandler::class);
    app()->bind(ExceptionHandler::class, fn () => $handler);

    expect(resolve(ExceptionHandler::class))->toBe($handler);
});

it('publishes its config', function (): void {
    expect(LivedashServiceProvider::pathsToPublish(LivedashServiceProvider::class, 'livedash-config'))
        ->toHaveCount(1);
});
