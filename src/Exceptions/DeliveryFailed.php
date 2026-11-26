<?php

declare(strict_types=1);

namespace Livedash\Laravel\Exceptions;

use RuntimeException;

/**
 * A queued batch livedash did not take. Never reported to livedash itself:
 * that would send another batch about the failed one, round and round.
 */
final class DeliveryFailed extends RuntimeException
{
    public static function batch(): self
    {
        return new self('livedash did not take the batch.');
    }
}
