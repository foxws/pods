<?php

declare(strict_types=1);

namespace Domain\Quadlets\DataObjects;

use Domain\Applications\DataObjects\SuspendIdleCommandData;
use Domain\Quadlets\Casts\ContainerQuadletName;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The background containers of an application that may pause when it's quiet, such as its queue
 * worker or Horizon, and how long without a visit that takes. Its website, database and
 * cache keep running. It's what Pods suggests when the user turns suspend on, which lpod's
 * APP suspend enable runs, with the file of visits the proxy writes.
 */
#[TypeScript]
class ManifestSuspendData extends Data
{
    public const string DefaultAfter = '15min';

    public const int MaximumContainers = 20;

    /**
     * @param  list<string>  $containers  container Quadlets of the application, by name without .container
     * @param  string  $after  how long without a visit counts as quiet, such as 15min
     * @param  SuspendIdleCommandData|null  $idle_command  exits 0 when there's no work left, which quiet also needs
     */
    public function __construct(
        #[WithCast(ContainerQuadletName::class)]
        public array $containers,
        public string $after,
        public ?SuspendIdleCommandData $idle_command,
    ) {}

    /**
     * @param  array<string, mixed>  $suspend  checked by ManifestData::ensureIsValid()
     */
    public static function fromManifest(array $suspend): self
    {
        return self::factory()->withoutMagicalCreation()->from([
            'containers' => array_values(array_map(strval(...), $suspend['containers'])),
            'after' => (string) ($suspend['after'] ?? self::DefaultAfter),
            'idle_command' => isset($suspend['idle_command']) ? SuspendIdleCommandData::fromLpod($suspend['idle_command']) : null,
        ]);
    }
}
