<?php

declare(strict_types=1);

namespace Support\Inertia\Responses;

use Domain\Environments\Models\Environment;
use Domain\Shared\Actions\ListActivity;
use Domain\Shared\DataObjects\ActivityData;
use Domain\Users\Models\User;
use Inertia\PropertyContext;
use Inertia\ProvidesInertiaProperty;

/**
 * What Pods works on in the background, for the navbar, to the users who may see every host.
 */
readonly class ActivityProperty implements ProvidesInertiaProperty
{
    public function __construct(
        protected ?User $user = null,
    ) {}

    /**
     * @return list<ActivityData>
     */
    public function toInertiaProperty(PropertyContext $context): array
    {
        if (! $this->user?->can('viewAny', Environment::class)) {
            return [];
        }

        return app(ListActivity::class)();
    }
}
