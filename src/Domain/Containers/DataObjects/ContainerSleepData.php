<?php

declare(strict_types=1);

namespace Domain\Containers\DataObjects;

use Domain\Applications\DataObjects\SleepUnitData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Whether a Quadlet's container sleeps with Sablier, for its page: the Quadlet that would sleep (its own,
 * or its pod's, since Sablier starts and stops a pod's containers with it), its unit while it opted in,
 * whether a route of its own reaches it, and whether a Sablier runs.
 */
#[TypeScript]
class ContainerSleepData extends Data
{
    public function __construct(
        public string $application,
        public string $quadlet,
        public ?SleepUnitData $unit,
        public bool $has_route,
        public bool $sablier,
    ) {}
}
