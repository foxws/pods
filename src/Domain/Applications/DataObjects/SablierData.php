<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Spatie\LaravelData\Data;

/**
 * A Sablier on the host that the proxy can send routes through: where the proxy reaches it, and
 * the network it joins for that.
 */
class SablierData extends Data
{
    /**
     * The port Sablier's server listens on by default.
     */
    public const int Port = 10000;

    public function __construct(
        public string $url,
        public string $network,
    ) {}
}
