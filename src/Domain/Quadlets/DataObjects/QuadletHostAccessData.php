<?php

declare(strict_types=1);

namespace Domain\Quadlets\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A line of a Quadlet file that reaches the host beyond its containers, as lpod quadlet check
 * reports it: a folder it bind-mounts (bind), a command systemd runs on the host (command),
 * arguments Quadlet passes to Podman unchecked (podman_args), or a kube's YAML (kube) or a build's
 * context (build), whose paths lpod doesn't read. The value is as the file writes it.
 */
#[TypeScript]
class QuadletHostAccessData extends Data
{
    public function __construct(
        public string $file,
        public string $kind,
        public string $key,
        public string $value,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        return new self(
            file: (string) $payload['file'],
            kind: (string) $payload['kind'],
            key: (string) $payload['key'],
            value: (string) $payload['value'],
        );
    }
}
