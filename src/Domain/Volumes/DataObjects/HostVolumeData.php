<?php

declare(strict_types=1);

namespace Domain\Volumes\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A named, bind, network or anonymous volume on the host.
 */
#[TypeScript]
class HostVolumeData extends Data
{
    use ReadsLpodPayloads;

    /**
     * @param  list<string>  $containers
     * @param  list<string>  $applications
     */
    public function __construct(
        public string $name,
        public ?string $quadlet,
        public string $driver = 'local',
        public ?string $mountpoint = null,
        public ?int $size = null,
        public string $type = 'named',
        public array $containers = [],
        public array $applications = [],
    ) {}

    /**
     * Only volumes in Podman's own storage: lpod refuses one backed by a folder or device on the
     * host, or an NFS share, whose archive would be all of it. Bind mounts aren't volumes.
     */
    public function isExportable(): bool
    {
        return in_array($this->type, ['named', 'anonymous'], true);
    }
}
