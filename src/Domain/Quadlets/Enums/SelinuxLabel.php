<?php

declare(strict_types=1);

namespace Domain\Quadlets\Enums;

use Foxws\Essentials\Concerns\HasLabels;
use Foxws\Essentials\Contracts\Enumerable;
use Spatie\LaravelOptions\Options;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The SELinux label of a host folder a container mounts, as an option of its Volume= line, so the
 * container can read it on a host with SELinux enforcing. Hosts without SELinux ignore it. Named
 * volumes don't need one, and a system folder must never get one.
 */
#[TypeScript]
enum SelinuxLabel: string implements Enumerable
{
    use HasLabels;

    /**
     * For this container and its pod only, since a pod shares one label.
     */
    case Private = 'Z';

    /**
     * Shared with other containers, such as a media folder several applications read.
     */
    case Shared = 'z';

    case None = 'none';

    /**
     * Every label, for the label select of a host folder.
     */
    public static function options(): Options
    {
        return Options::forEnum(self::class);
    }

    public function label(): string
    {
        return match ($this) {
            self::Private => __('Private (Z)'),
            self::Shared => __('Shared (z)'),
            self::None => __('No label'),
        };
    }

    /**
     * The option it adds to a Volume= line, such as Z in %h/Media:/media:ro,Z, or null for none.
     */
    public function option(): ?string
    {
        return $this === self::None ? null : $this->value;
    }
}
