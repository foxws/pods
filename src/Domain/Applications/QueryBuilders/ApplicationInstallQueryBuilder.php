<?php

declare(strict_types=1);

namespace Domain\Applications\QueryBuilders;

use Domain\Applications\Enums\ApplicationInstallStatus;
use Domain\Applications\Models\ApplicationInstall;
use Illuminate\Database\Eloquent\Builder;

/**
 * @template TModel of ApplicationInstall
 *
 * @extends Builder<TModel>
 */
class ApplicationInstallQueryBuilder extends Builder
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
            ->whereIn('status', ApplicationInstallStatus::unfinished())
            ->where('updated_at', '>=', now()->subSeconds(ApplicationInstall::StaleAfter));
    }
}
