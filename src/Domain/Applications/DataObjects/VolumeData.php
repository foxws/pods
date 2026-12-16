<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class VolumeData extends Data
{
    use ReadsLpodPayloads;

    public function __construct(
        public string $name,
        public ?int $size,
    ) {}
}
