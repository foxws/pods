<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Domain\Quadlets\Casts\ContainerQuadletName;
use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Attributes\WithCast;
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
    use ReadsLpodPayloads;

    public const int MaximumLength = 1024;

    public function __construct(
        #[WithCast(ContainerQuadletName::class)]
        public string $container,
        public string $command,
    ) {}
}
