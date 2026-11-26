<?php

declare(strict_types=1);

namespace Livedash\Laravel\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Livedash\Laravel\Client;
use Livedash\Laravel\Exceptions\DeliveryFailed;

/**
 * A batch of events sent from the queue (config livedash.queue), retried
 * when livedash cannot be reached.
 */
final class SendEvents implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30];

    /**
     * @param  list<array<string, mixed>>  $events
     */
    public function __construct(public readonly array $events) {}

    public function handle(Client $client): void
    {
        if (! $client->send($this->events)) {
            throw DeliveryFailed::batch();
        }
    }
}
