<?php

declare(strict_types=1);

use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\Http;
use Mettr\Laravel\Client;
use Mettr\Laravel\Exceptions\DeliveryFailed;
use Mettr\Laravel\Jobs\SendEvents;
use Mettr\Laravel\Jobs\SendSubscriptions;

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

it('waits in the queue encrypted, so no visitor\'s address sits there as text', function (): void {
    // A queue's payload as any driver writes it.
    $queue = new class extends NullQueue
    {
        public function payloadOf(object $job): string
        {
            return $this->createPayload($job, 'default');
        }
    };
    $queue->setContainer(app());

    $events = $queue->payloadOf(new SendEvents([['type' => 'pageview', 'ip' => '81.2.69.142']]));
    $subscriptions = $queue->payloadOf(new SendSubscriptions([['user_id' => 'user-7', 'mrr' => 19]]));

    expect($events)->not->toContain('81.2.69.142')
        ->and($subscriptions)->not->toContain('user-7')
        ->and(unserialize(decrypt(json_decode($events, true)['data']['command']))->events[0]['ip'])->toBe('81.2.69.142');
});
