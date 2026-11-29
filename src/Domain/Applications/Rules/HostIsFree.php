<?php

declare(strict_types=1);

namespace Domain\Applications\Rules;

use Domain\Applications\Actions\ImportRoutes;
use Domain\Environments\Models\Environment;
use Illuminate\Validation\Validator;
use Integrations\Lpod\Exceptions\LpodException;

/**
 * A hostname goes to one place, so another application of the host can't have it already. It's
 * checked after the other rules passed, since it imports the host's routes first when Pods hasn't
 * yet; when that fails, lpod is left to find out.
 */
class HostIsFree
{
    public function __construct(
        protected Environment $environment,
        protected string $application,
    ) {}

    /**
     * Adds an error to each route at $key whose hostname another application has.
     */
    public function __invoke(Validator $validator, string $key = 'routes'): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $hosts = collect((array) data_get($validator->getData(), $key, []))
            ->map(fn (mixed $route): string => strtolower((string) data_get($route, 'host')));

        if ($hosts->isEmpty()) {
            return;
        }

        try {
            app(ImportRoutes::class)->once($this->environment);
        } catch (LpodException) {
            return;
        }

        $taken = $this->environment->applicationRoutes()
            ->where('application', '!=', $this->application)
            ->whereIn('host', $hosts->all())
            ->pluck('application', 'host');

        foreach ($hosts as $index => $host) {
            if ($taken->has($host)) {
                $validator->errors()->add("{$key}.{$index}.host", __(':application has this hostname already.', ['application' => $taken->get($host)]));
            }
        }
    }
}
