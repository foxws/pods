<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A systemd timer lpod wrote for an application, which starts one of its containers on a schedule,
 * with when it runs next, when it last ran and how that ended.
 */
#[TypeScript]
class TimerData extends Data
{
    use ReadsLpodPayloads;

    /**
     * @param  list<string>  $on_calendar
     * @param  string|null  $last_result  the result of the container's service after its last run (success, exit-code, …), null before the first run and while it runs
     */
    public function __construct(
        public string $name,
        public string $unit,
        public string $container,
        public string $service,
        public array $on_calendar = [],
        public ?bool $persistent = null,
        public ?string $randomized_delay_sec = null,
        public ?string $timeout_start_sec = null,
        public bool $enabled = false,
        public bool $running = false,
        public ?string $next_run = null,
        public ?string $last_run = null,
        public ?string $last_result = null,
    ) {}
}
