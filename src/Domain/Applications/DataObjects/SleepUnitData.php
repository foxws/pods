<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Domain\Applications\Actions\SyncInstallation;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A unit of an application that sleeps with Sablier, as its pages show it: whether it runs now, the
 * hostnames whose visits wake it, and whether a route of its own reaches it, rather than the main route
 * only because none does, which suits suspend better. drop_in is the one local drop-in that opts it in,
 * which Pods can remove to stop it sleeping, or null when the Quadlet or another file opts it in.
 */
#[TypeScript]
class SleepUnitData extends Data
{
    /**
     * @param  list<string>  $woken_by
     */
    public function __construct(
        public string $quadlet,
        public string $unit,
        public bool $awake,
        public array $woken_by,
        public bool $has_route,
        public ?string $drop_in,
    ) {}

    /**
     * @param  list<RouteData>  $routes  the application's, with their targets
     * @param  list<string>  $running  the application's container Quadlets that run, without .container
     */
    public static function fromSleeper(SleepingUnitData $sleeper, array $routes, array $running): self
    {
        $dropIn = count($sleeper->opted_in_by) === 1 && preg_match(SyncInstallation::LocalDropInPattern, $sleeper->opted_in_by[0]) === 1
            ? $sleeper->opted_in_by[0]
            : null;

        return new self(
            quadlet: $sleeper->quadlet,
            unit: $sleeper->unit,
            awake: array_intersect($sleeper->containers, $running) !== [],
            woken_by: $sleeper->wokenBy($routes),
            has_route: $sleeper->hasRoute($routes),
            drop_in: $dropIn,
        );
    }
}
