<?php

declare(strict_types=1);

namespace Domain\Applications\Exceptions;

use RuntimeException;

/**
 * Proxy settings Pods refuses before it changes anything on the host.
 */
class CannotConfigureProxyException extends RuntimeException
{
    public static function dnsTokenMissing(string $provider): self
    {
        return new self("The wildcard mode needs an API token of {$provider} for the DNS challenge, and this host has none yet: enter it.");
    }
}
