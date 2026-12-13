<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Whether an application sleeps with Sablier: the units of its containers that opted in, and whether a
 * Sablier runs on the host to start them on a visit.
 */
#[TypeScript]
class ApplicationSleepData extends Data
{
    /**
     * @param  list<string>  $units
     */
    public function __construct(
        public array $units,
        public bool $sablier,
    ) {}
}
