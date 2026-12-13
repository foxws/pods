<?php

declare(strict_types=1);

namespace Domain\Applications\Exceptions;

use RuntimeException;

/**
 * Sleeping with Sablier that Pods refuses before it writes to the host, so nothing changes there.
 */
class CannotSleepApplicationException extends RuntimeException
{
    public static function suspended(): self
    {
        return new self('Suspend pauses its background work already, and the two would fight over its containers. Turn suspend off first.');
    }
}
