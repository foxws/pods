<?php

declare(strict_types=1);

namespace Domain\Shared\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;

class PruneResultData extends Data
{
    use ReadsLpodPayloads;

    /**
     * @param  list<string>  $removed
     */
    public function __construct(
        public array $removed = [],
        public ?int $reclaimed = null,
    ) {}
}
