<?php

declare(strict_types=1);

namespace Domain\Environments\QueryBuilders;

use Domain\Environments\Models\Environment;
use Illuminate\Database\Eloquent\Builder;

/**
 * @template TModel of Environment
 *
 * @extends Builder<TModel>
 */
class EnvironmentQueryBuilder extends Builder
{
    /**
     * The local host first, then by name, as the sidebar and lists show them.
     *
     * @return $this
     */
    public function ordered(): static
    {
        return $this->orderByDesc('is_local')->orderBy('name');
    }

    /**
     * The environment with this name or ULID, as the commands take it; every one without a search.
     *
     * @return $this
     */
    public function searchBy(?string $search): static
    {
        return $this->when($search, fn (self $query) => $query->where(fn (self $query) => $query->where('name', $search)->orWhere('ulid', $search)));
    }

    /**
     * @return $this
     */
    public function local(): static
    {
        return $this->where('is_local', true);
    }

    /**
     * The environments Pods keeps something for per application: installations, pins or routes.
     *
     * @return $this
     */
    public function withApplicationRecords(): static
    {
        return $this->where(fn (self $query) => $query->has('installations')->orHas('pins')->orHas('applicationRoutes'));
    }
}
