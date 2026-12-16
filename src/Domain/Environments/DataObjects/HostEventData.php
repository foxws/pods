<?php

declare(strict_types=1);

namespace Domain\Environments\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Something that happened to a container or image on the host, from podman events.
 */
#[TypeScript]
class HostEventData extends Data
{
    use ReadsLpodPayloads;

    public function __construct(
        public ?string $time,
        public string $type,
        public string $action,
        public string $name,
        public ?string $image,
        public ?string $application,
        public ?int $exit_code,
    ) {}
}
