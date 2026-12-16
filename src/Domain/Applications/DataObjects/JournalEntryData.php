<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class JournalEntryData extends Data
{
    use ReadsLpodPayloads;

    public function __construct(
        public string $time,
        public string $unit,
        public string $message,
        public int $priority = 6,
    ) {}
}
