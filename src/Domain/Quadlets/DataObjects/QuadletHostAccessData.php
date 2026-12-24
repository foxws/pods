<?php

declare(strict_types=1);

namespace Domain\Quadlets\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A line of a Quadlet file, or of a drop-in next to one, that reaches the host beyond its containers, as lpod quadlet check
 * reports it: a folder it bind-mounts (bind), a command systemd runs on the host (command),
 * arguments Quadlet passes to Podman unchecked (podman_args), or a kube's YAML (kube) or a build's
 * context (build), whose paths lpod doesn't read. The value is as the file writes it.
 */
#[TypeScript]
class QuadletHostAccessData extends Data
{
    use ReadsLpodPayloads;

    public function __construct(
        public string $file,
        public string $kind,
        public string $key,
        public string $value,
    ) {}
}
