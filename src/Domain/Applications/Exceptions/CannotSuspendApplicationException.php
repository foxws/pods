<?php

declare(strict_types=1);

namespace Domain\Applications\Exceptions;

use RuntimeException;

/**
 * Suspend Pods refuses before it asks the host, so nothing changes there.
 */
class CannotSuspendApplicationException extends RuntimeException
{
    public static function sleepsWithSablier(): self
    {
        return new self('It sleeps with Sablier, which stops all of it while nobody visits. Remove its [X-Sablier] drop-in first to suspend its background work instead.');
    }

    public static function homeUnknown(): self
    {
        return new self("Pods doesn't know this host user's home directory, where the proxy writes the visits that wake paused containers. Update lpod in the host's settings, then Check again.");
    }
}
