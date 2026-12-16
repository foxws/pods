<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What suspend last decided, every minute or on a visit: keep things as they are, pause the
 * containers, or wake the ones it paused, and why, such as "no visit for 15m0s".
 */
#[TypeScript]
class SuspendDecisionData extends Data
{
    use ReadsLpodPayloads;

    /**
     * @param  string  $action  keep, pause or wake
     * @param  list<string>  $containers  the containers it paused or woke
     */
    public function __construct(
        public string $action = 'keep',
        public array $containers = [],
        public string $reason = '',
        public ?string $at = null,
    ) {}
}
