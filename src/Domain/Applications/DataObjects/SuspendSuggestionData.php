<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Domain\Quadlets\DataObjects\ManifestSuspendData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the suspend dialog starts from: the containers that may pause (every container Quadlet of
 * the application but its main one), the settings to suggest, and the visits file Pods gives
 * lpod, which is null while Pods doesn't know the host user's home directory.
 */
#[TypeScript]
class SuspendSuggestionData extends Data
{
    /**
     * @param  list<string>  $containers
     */
    public function __construct(
        public array $containers,
        public ManifestSuspendData $settings,
        public bool $from_manifest,
        public ?string $visits,
    ) {}
}
