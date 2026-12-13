<?php

declare(strict_types=1);

namespace Domain\Applications\Exceptions;

use RuntimeException;

/**
 * Suspend Pods refuses before it asks the host, so nothing changes there.
 */
class CannotSuspendApplicationException extends RuntimeException
{
    /**
     * @param  list<string>  $containers
     */
    public static function sleepsWithSablier(array $containers): self
    {
        return new self(__(':containers sleep with Sablier already, which stops them while nobody visits. Pick other containers, or remove their [X-Sablier] drop-in first.', ['containers' => implode(', ', $containers)]));
    }

    public static function homeUnknown(): self
    {
        return new self("Pods doesn't know this host user's home directory, where the proxy writes the visits that wake paused containers. Update lpod in the host's settings, then Check again.");
    }
}
