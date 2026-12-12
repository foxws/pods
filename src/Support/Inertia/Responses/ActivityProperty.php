<?php

declare(strict_types=1);

namespace Support\Inertia\Responses;

use Domain\Environments\Models\Environment;
use Domain\Shared\Actions\ListActivity;
use Domain\Shared\DataObjects\ActivityData;
use Domain\Shared\Events\ActivityChanged;
use Domain\Users\Models\User;
use Inertia\AlwaysProp;
use Inertia\Inertia;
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
     * The shared prop: with every response, partial reloads too, and reloaded on its own when
     * `ActivityChanged` is broadcast, for the users who may listen on its channel.
     */
    public static function shared(?User $user): AlwaysProp
    {
        $prop = Inertia::always(new self($user));

        if (! self::isVisibleTo($user)) {
            return $prop;
        }

        return $prop->live(on: ActivityChanged::class, channel: ActivityChanged::channel());
    }

    /**
     * @return list<ActivityData>
     */
    public function toInertiaProperty(PropertyContext $context): array
    {
        if (! self::isVisibleTo($this->user)) {
            return [];
        }

        return app(ListActivity::class)();
    }

    protected static function isVisibleTo(?User $user): bool
    {
        return $user?->can('viewAny', Environment::class) ?? false;
    }
}
