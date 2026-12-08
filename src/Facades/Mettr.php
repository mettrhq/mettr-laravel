<?php

declare(strict_types=1);

namespace Mettr\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use Mettr\Laravel\Client;

/**
 * @method static void event(string $name, array<string, scalar|null> $props = [], ?string $userId = null, ?string $url = null)
 * @method static void error(string $name, array<string, scalar|null> $props = [])
 * @method static void subscription(string $id, string $status, int|float $amount, string $currency, string $interval = 'month', int $intervalCount = 1, ?string $userId = null, ?string $plan = null, ?\DateTimeInterface $startedAt = null, ?\DateTimeInterface $canceledAt = null, ?\DateTimeInterface $changedAt = null)
 * @method static void subscriptions(list<array<string, mixed>> $subscriptions)
 * @method static string|null userSignature(string $userId)
 * @method static void flush()
 * @method static list<array<string, mixed>> pending()
 *
 * @see Client
 */
final class Mettr extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Client::class;
    }
}
