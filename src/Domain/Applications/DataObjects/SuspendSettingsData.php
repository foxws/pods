<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What lpod's "APP suspend enable" takes on stdin, and what "suspend status" says it was enabled with:
 * the background containers that pause while the application is quiet, how long that takes, the
 * optional idle command, and the file the proxy writes a line to for each visit.
 */
#[TypeScript]
class SuspendSettingsData extends Data
{
    /**
     * @param  list<string>  $containers  container Quadlets of the application, by name without .container
     */
    public function __construct(
        public array $containers,
        public string $after,
        public ?SuspendIdleCommandData $idle_command,
        public string $visits,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        return new self(
            containers: array_values(array_map(strval(...), $payload['containers'] ?? [])),
            after: (string) ($payload['after'] ?? ''),
            idle_command: isset($payload['idle_command']) ? SuspendIdleCommandData::fromLpod($payload['idle_command']) : null,
            visits: (string) ($payload['visits'] ?? ''),
        );
    }

    /**
     * @return array{containers: list<string>, after: string, idle_command: array{container: string, command: string}|null, visits: string}
     */
    public function forLpod(): array
    {
        return [
            'containers' => $this->containers,
            'after' => $this->after,
            'idle_command' => $this->idle_command !== null
                ? ['container' => $this->idle_command->container, 'command' => $this->idle_command->command]
                : null,
            'visits' => $this->visits,
        ];
    }
}
