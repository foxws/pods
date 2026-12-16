<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A file of an application on the host, as lpod's APP files lists it. A Quadlet's unit is the
 * service Quadlet generates from it (lpod 4.11.0), with ServiceName= from its drop-ins, such as
 * NAME.service or NAME-pod.service; it's null for a drop-in, and for a Quadlet Podman can't read.
 */
#[TypeScript]
class QuadletFileData extends Data
{
    public function __construct(
        public string $name,
        public string $path,
        public string $content,
        public ?string $unit = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        return new self(
            name: (string) $payload['name'],
            path: (string) $payload['path'],
            content: (string) $payload['content'],
            unit: isset($payload['unit']) ? (string) $payload['unit'] : null,
        );
    }
}
