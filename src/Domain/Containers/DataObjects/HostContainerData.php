<?php

declare(strict_types=1);

namespace Domain\Containers\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A container on the host, whether a Quadlet manages it or not.
 */
#[TypeScript]
class HostContainerData extends Data
{
    use ReadsLpodPayloads;

    /**
     * @param  list<string>  $ports
     * @param  int|null  $memory_limit  the lower of its own Memory= and its unit's MemoryMax=, in bytes, or null without a limit
     */
    public function __construct(
        public ?string $id,
        public string $name,
        public ?string $image,
        public string $state = 'unknown',
        public ?string $health = null,
        public ?int $exit_code = null,
        public ?string $application = null,
        public ?string $quadlet = null,
        public ?string $unit = null,
        public ?string $pod = null,
        public array $ports = [],
        public ?float $cpu = null,
        public ?int $memory = null,
        public ?int $memory_limit = null,
        public ?string $started_at = null,
    ) {}
}
