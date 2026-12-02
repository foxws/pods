<?php

declare(strict_types=1);

namespace Domain\Quadlets\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The result of running Quadlet files through podman quadlet --dryrun, and what they reach on the
 * host beyond their containers (lpod 4.7.0; empty from an older lpod).
 */
#[TypeScript]
class QuadletCheckData extends Data
{
    /**
     * @param  list<string>  $errors
     * @param  list<string>  $units
     * @param  list<QuadletHostAccessData>  $host_access
     */
    public function __construct(
        public bool $valid,
        public array $errors,
        public array $units,
        public array $host_access = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        return new self(
            valid: (bool) ($payload['valid'] ?? false),
            errors: array_values(array_map(strval(...), $payload['errors'] ?? [])),
            units: array_values(array_map(strval(...), $payload['units'] ?? [])),
            host_access: array_values(array_map(QuadletHostAccessData::fromLpod(...), $payload['host_access'] ?? [])),
        );
    }
}
