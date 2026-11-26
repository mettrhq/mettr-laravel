<?php

declare(strict_types=1);

namespace Livedash\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use Livedash\Laravel\Client;

/**
 * @method static void event(string $name, array<string, scalar|null> $props = [], ?string $userId = null)
 * @method static void error(string $name, array<string, scalar|null> $props = [])
 * @method static void flush()
 * @method static list<array<string, mixed>> pending()
 *
 * @see Client
 */
final class Live extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Client::class;
    }
}
