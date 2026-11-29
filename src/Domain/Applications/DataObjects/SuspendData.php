<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Whether an application's background containers pause while it's quiet, as lpod's "APP suspend
 * status" says: the settings it was enabled with, what's paused now and since when, and its last
 * decision.
 */
#[TypeScript]
class SuspendData extends Data
{
    /**
     * @param  list<string>  $paused
     */
    public function __construct(
        public bool $enabled,
        public ?SuspendSettingsData $settings,
        public array $paused,
        public ?string $paused_at,
        public ?SuspendDecisionData $last,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        $enabled = (bool) ($payload['enabled'] ?? false);

        return new self(
            enabled: $enabled,
            settings: $enabled ? SuspendSettingsData::fromLpod($payload) : null,
            paused: array_values(array_map(strval(...), $payload['paused'] ?? [])),
            paused_at: $payload['paused_at'] ?? null,
            last: isset($payload['last']) ? SuspendDecisionData::fromLpod($payload['last']) : null,
        );
    }
}
