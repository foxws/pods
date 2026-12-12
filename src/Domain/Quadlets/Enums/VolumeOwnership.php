<?php

declare(strict_types=1);

namespace Domain\Quadlets\Enums;

use Foxws\Essentials\Concerns\HasLabels;
use Foxws\Essentials\Contracts\Enumerable;
use Spatie\LaravelOptions\Options;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Who owns what a container mounts, as an option of its Volume= line. U changes the owner of the
 * folder and everything in it to the container's user on every start, on every host: on a rootless
 * host that's one of the user's subordinate UIDs, so the files can't be edited on the host without
 * podman unshare. A system folder must never get it.
 */
#[TypeScript]
enum VolumeOwnership: string implements Enumerable
{
    use HasLabels;

    case Keep = 'keep';

    case Container = 'U';

    /**
     * Every ownership, for the ownership select of a volume.
     */
    public static function options(): Options
    {
        return Options::forEnum(self::class);
    }

    public function label(): string
    {
        return match ($this) {
            self::Keep => __('Keep owner'),
            self::Container => __('Container user (U)'),
        };
    }

    /**
     * The option it adds to a Volume= line, U, or null to keep the owner.
     */
    public function option(): ?string
    {
        return $this === self::Container ? $this->value : null;
    }
}
