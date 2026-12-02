<?php

declare(strict_types=1);

namespace Domain\Quadlets\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Whether a directory of a branch, or the nearest pods.yml above it, changed since a commit, and the
 * newest commit (in full) that changed it, or null when the directory is gone from the branch.
 */
#[TypeScript]
class QuadletPathChangeData extends Data
{
    public function __construct(
        public string $path,
        public string $since,
        public bool $changed,
        public ?string $commit,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        return new self(
            path: (string) $payload['path'],
            since: (string) $payload['since'],
            changed: (bool) $payload['changed'],
            commit: is_string($payload['commit'] ?? null) ? $payload['commit'] : null,
        );
    }
}
