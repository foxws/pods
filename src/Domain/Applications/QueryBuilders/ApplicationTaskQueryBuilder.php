<?php

declare(strict_types=1);

namespace Domain\Applications\QueryBuilders;

use Domain\Applications\Enums\ApplicationTaskStatus;
use Domain\Applications\Models\ApplicationTask;
use Illuminate\Database\Eloquent\Builder;

/**
 * @template TModel of ApplicationTask
 *
 * @extends Builder<TModel>
 */
class ApplicationTaskQueryBuilder extends Builder
{
    /**
     * @return $this
     */
    public function of(string $application): static
    {
        return $this->where('application', $application);
    }

    /**
     * Installs that wait or run, leaving out ones a worker lost without finishing them, which
     * would otherwise keep the application from being installed again.
     *
     * @return $this
     */
    public function unfinished(): static
    {
        return $this
            ->whereIn('status', ApplicationTaskStatus::unfinished())
            ->where('updated_at', '>=', now()->subSeconds(ApplicationTask::StaleAfter));
    }
}
