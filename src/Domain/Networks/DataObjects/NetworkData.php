<?php

declare(strict_types=1);

namespace Domain\Networks\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class NetworkData extends Data
{
    use ReadsLpodPayloads;

    /**
     * @param  list<string>  $applications
     */
    public function __construct(
        public string $name,
        public ?string $quadlet,
        public string $driver = 'bridge',
        public ?string $subnet = null,
        public ?string $gateway = null,
        public bool $dns = false,
        public bool $internal = false,
        public bool $ipv6 = false,
        public int $containers = 0,
        public array $applications = [],
        public bool $default = false,
    ) {}
}
