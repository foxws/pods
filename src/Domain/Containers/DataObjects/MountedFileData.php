<?php

declare(strict_types=1);

namespace Domain\Containers\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;

/**
 * A file in a folder a container bind-mounts from the host, as lpod's "APP mount read" gives it: its
 * path inside the container, where it is on the host, and its content.
 */
class MountedFileData extends Data
{
    use ReadsLpodPayloads;

    public function __construct(
        public string $path,
        public string $host,
        public string $content = '',
    ) {}
}
