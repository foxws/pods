<?php

declare(strict_types=1);

namespace Domain\Quadlets\Enums;

use Foxws\Essentials\Concerns\HasLabels;
use Foxws\Essentials\Contracts\Enumerable;
use Spatie\LaravelOptions\Options;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Whether a container can write to a volume or host folder it mounts, as an option of its Volume= line.
 */
#[TypeScript]
enum VolumeMode: string implements Enumerable
{
    use HasLabels;

    case ReadWrite = 'rw';
    case ReadOnly = 'ro';

    /**
     * Every mode, for the mode select of a volume.
     */
    public static function options(): Options
    {
        return Options::forEnum(self::class);
    }

    public function label(): string
    {
        return match ($this) {
            self::ReadWrite => __('Read-write'),
            self::ReadOnly => __('Read-only'),
        };
    }

    /**
     * The option it adds to a Volume= line, ro, or null for read-write, which Podman mounts by default.
     */
    public function option(): ?string
    {
        return $this === self::ReadOnly ? $this->value : null;
    }
}
