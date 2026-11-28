<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Mettr\Laravel\Client;
use Mettr\Laravel\Exceptions\DeliveryFailed;
use Mettr\Laravel\Jobs\SendEvents;

it('sends its batch from the queue', function (): void {
    Http::fake(['mettr.test/*' => Http::response(['accepted' => 1], 202)]);

    (new SendEvents([['type' => 'event', 'name' => 'upgrade']]))->handle(resolve(Client::class));

    Http::assertSentCount(1);
});

it('fails, to be tried again, when mettr does not take it', function (): void {
    Http::fake(['mettr.test/*' => Http::response(status: 503)]);

    $job = new SendEvents([['type' => 'event', 'name' => 'upgrade']]);

    expect(fn () => $job->handle(resolve(Client::class)))->toThrow(DeliveryFailed::class, 'mettr did not take the batch.')
        ->and($job->tries)->toBe(3)
        ->and($job->backoff)->toBe([5, 30]);
});
