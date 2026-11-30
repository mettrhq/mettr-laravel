<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mettr\Laravel\Client;
use Mettr\Laravel\Exceptions\DeliveryFailed;
use Mettr\Laravel\Jobs\SendSubscriptions;

it('sends its subscriptions from the queue', function (): void {
    Http::fake(['mettr.test/*' => Http::response(['accepted' => 1])]);

    (new SendSubscriptions([['id' => 'sub_1', 'status' => 'active', 'amount' => 9, 'currency' => 'USD', 'interval' => 'month']]))->handle(resolve(Client::class));

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://mettr.test/api/v1/subscriptions');
});

it('fails, to be tried again, when mettr does not take them', function (): void {
    Http::fake(['mettr.test/*' => Http::response(status: 503)]);

    $job = new SendSubscriptions([['id' => 'sub_1']]);

    expect(fn () => $job->handle(resolve(Client::class)))->toThrow(DeliveryFailed::class)
        ->and($job->tries)->toBe(3)
        ->and($job->backoff)->toBe([5, 30]);
});
