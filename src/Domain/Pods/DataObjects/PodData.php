<?php

declare(strict_types=1);

namespace Domain\Pods\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A Podman pod on the host, whether a .pod or .kube Quadlet manages it or not.
 */
#[TypeScript]
class PodData extends Data
{
    use ReadsLpodPayloads;

    /**
     * @param  list<string>  $ports
     * @param  list<string>  $networks
     */
    public function __construct(
        public ?string $id,
        public string $name,
        public string $status = 'unknown',
        public ?string $application = null,
        public ?string $quadlet = null,
        public ?string $unit = null,
        public int $containers = 0,
        public int $running = 0,
        public array $ports = [],
        public array $networks = [],
        public ?string $created_at = null,
    ) {}
}
