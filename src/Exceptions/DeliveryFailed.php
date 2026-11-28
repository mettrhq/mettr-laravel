<?php

declare(strict_types=1);

namespace Mettr\Laravel\Exceptions;

use RuntimeException;

/**
 * A queued batch mettr did not take. Never reported to mettr itself:
 * that would send another batch about the failed one, round and round.
 */
final class DeliveryFailed extends RuntimeException
{
    public static function batch(): self
    {
        return new self('mettr did not take the batch.');
    }
}
