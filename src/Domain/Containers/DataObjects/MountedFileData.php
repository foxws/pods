<?php

declare(strict_types=1);

namespace Domain\Containers\DataObjects;

use Spatie\LaravelData\Data;

/**
 * A file in a folder a container bind-mounts from the host, as lpod's "APP mount read" gives it: its
 * path inside the container, where it is on the host, and its content.
 */
class MountedFileData extends Data
{
    public function __construct(
        public string $path,
        public string $host,
        public string $content,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        return new self(
            path: (string) $payload['path'],
            host: (string) $payload['host'],
            content: (string) ($payload['content'] ?? ''),
        );
    }
}
