<?php

declare(strict_types=1);

namespace Domain\Containers\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class ContainerMountData extends Data
{
    use ReadsLpodPayloads;

    public function __construct(
        public string $source,
        public string $destination,
        public ?string $mode,
        public string $type = 'volume',
    ) {}
}
