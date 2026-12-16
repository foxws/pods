<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class ContainerData extends Data
{
    use ReadsLpodPayloads;

    public function __construct(
        public string $name,
        public ?string $image,
        public string $state = 'unknown',
        public ?float $cpu = null,
        public ?int $memory = null,
    ) {}
}
