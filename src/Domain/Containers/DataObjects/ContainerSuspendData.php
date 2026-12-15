<?php

declare(strict_types=1);

namespace Domain\Containers\DataObjects;

use Domain\Applications\DataObjects\SuspendData;
use Domain\Applications\DataObjects\SuspendSuggestionData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Whether suspend pauses a Quadlet's container, for its page: the name suspend knows it by (its Quadlet's,
 * without `.container`), its application's suspend status, and what to fill the settings in with, from the
 * application's pods.yml when it has a suspend block.
 */
#[TypeScript]
class ContainerSuspendData extends Data
{
    public function __construct(
        public string $application,
        public string $container,
        public SuspendData $suspend,
        public SuspendSuggestionData $suggestion,
    ) {}
}
