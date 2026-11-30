<?php

declare(strict_types=1);

namespace Domain\Quadlets\Enums;

use Foxws\Essentials\Concerns\HasLabels;
use Foxws\Essentials\Contracts\Enumerable;
use Spatie\LaravelOptions\Options;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The unit types Pods installs as Quadlets, by their file extension. Each takes drop-ins in a
 * NAME.TYPE.d folder, which fill in the section of the same name. Podman also has .artifact,
 * which Pods doesn't install.
 */
#[TypeScript]
enum QuadletType: string implements Enumerable
{
    use HasLabels;

    case Container = 'container';
    case Pod = 'pod';
    case Volume = 'volume';
    case Network = 'network';
    case Kube = 'kube';
    case Image = 'image';
    case Build = 'build';

    /**
     * The shared prop quadletTypes, with each type's section.
     */
    public static function options(): Options
    {
        return Options::forEnum(self::class)->append(fn (self $type): array => [
            'section' => $type->section(),
        ]);
    }

    /**
     * The extensions as a regex alternation, such as container|pod, for patterns of file names.
     */
    public static function pattern(): string
    {
        return implode('|', array_map(fn (self $type): string => $type->value, self::cases()));
    }

    public function label(): string
    {
        return match ($this) {
            self::Container => __('Container'),
            self::Pod => __('Pod'),
            self::Volume => __('Volume'),
            self::Network => __('Network'),
            self::Kube => __('Kube'),
            self::Image => __('Image'),
            self::Build => __('Build'),
        };
    }

    /**
     * The section of its unit, and of a drop-in for it, such as [Container].
     */
    public function section(): string
    {
        return ucfirst($this->value);
    }
}
