<?php

declare(strict_types=1);

namespace Domain\Images\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class ImageData extends Data
{
    use ReadsLpodPayloads;

    /**
     * @param  list<string>  $used_by
     */
    public function __construct(
        public string $id,
        public ?string $repository,
        public ?string $tag,
        public ?int $size,
        public ?string $created_at,
        public array $used_by = [],
        public int $containers = 0,
        public bool $dangling = false,
        public ?string $auto_update = null,
        public ?string $update = null,
    ) {}
}
