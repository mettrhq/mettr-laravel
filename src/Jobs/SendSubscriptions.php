<?php

declare(strict_types=1);

namespace Mettr\Laravel\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Mettr\Laravel\Client;
use Mettr\Laravel\Exceptions\DeliveryFailed;

/**
 * A batch of the app's own subscriptions sent from the queue (config
 * mettr.queue), retried when mettr cannot be reached.
 */
final class SendSubscriptions implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30];

    /**
     * @param  list<array<string, mixed>>  $subscriptions
     */
    public function __construct(public readonly array $subscriptions) {}

    public function handle(Client $client): void
    {
        if (! $client->sendSubscriptions($this->subscriptions)) {
            throw DeliveryFailed::batch();
        }
    }
}
