<?php

declare(strict_types=1);

namespace Domain\Applications\Enums;

use Foxws\Essentials\Concerns\HasLabels;
use Foxws\Essentials\Contracts\Enumerable;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What an install or a removal in the background does, in order. Only the steps a task needs are shown.
 */
#[TypeScript]
enum TaskStep: string implements Enumerable
{
    use HasLabels;

    case Files = 'files';
    case DropIns = 'drop-ins';
    case Start = 'start';
    case Timers = 'timers';
    case Routes = 'routes';
    case Unroute = 'unroute';
    case Remove = 'remove';

    public function label(): string
    {
        return match ($this) {
            self::Files => __('Install the Quadlet files'),
            self::DropIns => __('Write the drop-ins'),
            self::Start => __('Start the units'),
            self::Timers => __('Set up the timers'),
            self::Routes => __('Route the hostnames'),
            self::Unroute => __('Take the hostnames off the proxy'),
            self::Remove => __('Stop and remove the application'),
        };
    }
}
