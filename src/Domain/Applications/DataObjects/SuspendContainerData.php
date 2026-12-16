<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A container Quadlet suspend could pause, as lpod's APP suspend containers lists it: by name
 * (without .container), with its unit and the units of the application that need it directly
 * (Requires=, Requisite=, BindsTo=, PartOf= or StopPropagatedFrom=), which systemd would stop with it.
 */
#[TypeScript]
class SuspendContainerData extends Data
{
    /**
     * @param  list<string>  $needed_by
     */
    public function __construct(
        public string $name,
        public string $unit,
        public array $needed_by,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        return new self(
            name: (string) $payload['name'],
            unit: (string) $payload['unit'],
            needed_by: array_values(array_map(strval(...), $payload['needed_by'] ?? [])),
        );
    }

    /**
     * Whether it can pause on its own: no unit of the application needs it, so lpod never refuses it.
     */
    public function pausesAlone(): bool
    {
        return $this->needed_by === [];
    }
}
