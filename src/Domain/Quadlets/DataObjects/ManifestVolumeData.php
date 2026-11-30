<?php

declare(strict_types=1);

namespace Domain\Quadlets\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A bind volume of the application whose folder on the host Pods asks for when installing,
 * such as the checkout a development setup mounts. Its Device= is the default; another
 * folder goes in a drop-in, so the Quadlet files never change.
 */
#[TypeScript]
class ManifestVolumeData extends Data
{
    /**
     * @param  string  $name  the volume Quadlet, without .volume
     * @param  string|null  $build  a build Quadlet, without .build, whose paths in that folder move with it
     * @param  string|null  $follows  another of the volumes, which this one moves along with while its folder is inside that one's
     */
    public function __construct(
        public string $name,
        public ?string $label,
        public ?string $description,
        public ?string $build,
        public ?string $follows = null,
    ) {}
}
