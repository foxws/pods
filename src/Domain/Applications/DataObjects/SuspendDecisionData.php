<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What suspend last decided, every minute or on a visit: keep things as they are, pause the
 * containers, or wake the ones it paused, and why, such as "no visit for 15m0s".
 */
#[TypeScript]
class SuspendDecisionData extends Data
{
    /**
     * @param  string  $action  keep, pause or wake
     * @param  list<string>  $containers  the containers it paused or woke
     */
    public function __construct(
        public string $action,
        public array $containers,
        public string $reason,
        public ?string $at,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        return new self(
            action: (string) ($payload['action'] ?? 'keep'),
            containers: array_values(array_map(strval(...), $payload['containers'] ?? [])),
            reason: (string) ($payload['reason'] ?? ''),
            at: $payload['at'] ?? null,
        );
    }
}
