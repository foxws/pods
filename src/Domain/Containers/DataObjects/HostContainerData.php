<?php

declare(strict_types=1);

namespace Domain\Containers\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A container on the host, whether a Quadlet manages it or not.
 */
#[TypeScript]
class HostContainerData extends Data
{
    /**
     * @param  list<string>  $ports
     * @param  int|null  $memory_limit  the lower of its own Memory= and its unit's MemoryMax=, in bytes, or null without a limit
     */
    public function __construct(
        public ?string $id,
        public string $name,
        public ?string $image,
        public string $state,
        public ?string $health,
        public ?int $exit_code,
        public ?string $application,
        public ?string $quadlet,
        public ?string $unit,
        public ?string $pod,
        public array $ports,
        public ?float $cpu,
        public ?int $memory,
        public ?int $memory_limit,
        public ?string $started_at,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        return new self(
            id: isset($payload['id']) ? (string) $payload['id'] : null,
            name: (string) $payload['name'],
            image: $payload['image'] ?? null,
            state: (string) ($payload['state'] ?? 'unknown'),
            health: $payload['health'] ?? null,
            exit_code: isset($payload['exit_code']) ? (int) $payload['exit_code'] : null,
            application: $payload['application'] ?? null,
            quadlet: $payload['quadlet'] ?? null,
            unit: $payload['unit'] ?? null,
            pod: $payload['pod'] ?? null,
            ports: array_values(array_map(strval(...), $payload['ports'] ?? [])),
            cpu: isset($payload['cpu']) ? (float) $payload['cpu'] : null,
            memory: isset($payload['memory']) ? (int) $payload['memory'] : null,
            memory_limit: isset($payload['memory_limit']) ? (int) $payload['memory_limit'] : null,
            started_at: $payload['started_at'] ?? null,
        );
    }
}
