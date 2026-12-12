<?php

declare(strict_types=1);

namespace Domain\Applications\Enums;

use Foxws\Essentials\Concerns\HasLabels;
use Foxws\Essentials\Contracts\Enumerable;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What an install in the background does, in order. Only the steps an install needs are shown.
 */
#[TypeScript]
enum InstallStep: string implements Enumerable
{
    use HasLabels;

    case Files = 'files';
    case DropIns = 'drop-ins';
    case Start = 'start';
    case Timers = 'timers';
    case Routes = 'routes';

    public function label(): string
    {
        return match ($this) {
            self::Files => __('Install the Quadlet files'),
            self::DropIns => __('Write the drop-ins'),
            self::Start => __('Start the units'),
            self::Timers => __('Set up the timers'),
            self::Routes => __('Route the hostnames'),
        };
    }

    /**
     * Whether a failure of this step still leaves the application installed.
     */
    public function isOptional(): bool
    {
        return $this === self::Timers || $this === self::Routes;
    }
}
