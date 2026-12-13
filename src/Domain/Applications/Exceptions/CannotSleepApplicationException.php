<?php

declare(strict_types=1);

namespace Domain\Applications\Exceptions;

use RuntimeException;

/**
 * Sleeping with Sablier that Pods refuses before it writes to the host, for a container suspend stops already, so nothing changes there.
 */
class CannotSleepApplicationException extends RuntimeException
{
    public static function suspended(string $container): self
    {
        return new self(__('Suspend stops :container already while nobody visits, and the two would fight over it. Take :container out of suspend\'s containers first, or let another container sleep.', ['container' => $container]));
    }
}
