<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Spatie\LaravelData\Data;

/**
 * A unit of an application that sleeps with Sablier, and the names the proxy reaches it by: a
 * container's name, or for a pod, the pod's and those of its containers. A route whose upstream
 * names one of them wakes it.
 */
class SleepingUnitData extends Data
{
    /**
     * @param  list<string>  $names
     */
    public function __construct(
        public string $unit,
        public array $names,
    ) {}

    /**
     * Whether a route's target, such as systemd-hello:8000, reaches the unit.
     */
    public function isReachedBy(string $target): bool
    {
        return in_array(strtolower(explode(':', $target, 2)[0]), $this->names, true);
    }
}
