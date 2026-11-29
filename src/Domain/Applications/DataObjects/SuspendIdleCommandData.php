<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A command that exits 0 when a quiet application has no work left, such as laravel-podman's
 * php artisan podman:idle. lpod runs it with sh -c in one of the application's running
 * containers, as that container's own user, before suspend pauses anything.
 */
#[TypeScript]
class SuspendIdleCommandData extends Data
{
    public const int MaximumLength = 1024;

    public function __construct(
        public string $container,
        public string $command,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        return new self(
            container: (string) $payload['container'],
            command: (string) $payload['command'],
        );
    }
}
