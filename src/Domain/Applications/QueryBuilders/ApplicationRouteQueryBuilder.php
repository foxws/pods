<?php

declare(strict_types=1);

namespace Domain\Applications\QueryBuilders;

use Domain\Applications\Models\ApplicationRoute;
use Illuminate\Database\Eloquent\Builder;

/**
 * @template TModel of ApplicationRoute
 *
 * @extends Builder<TModel>
 */
class ApplicationRouteQueryBuilder extends Builder
{
    /**
     * @return $this
     */
    public function of(string $application): static
    {
        return $this->where('application', $application);
    }

    /**
     * @return $this
     */
    public function notOf(string $application): static
    {
        return $this->where('application', '!=', $application);
    }

    /**
     * @param  list<string>  $applications
     * @return $this
     */
    public function notOfAny(array $applications): static
    {
        return $this->whereNotIn('application', $applications);
    }

    /**
     * In the order the user gave them.
     *
     * @return $this
     */
    public function ordered(): static
    {
        return $this->orderBy('position');
    }
}
