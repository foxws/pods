<?php

declare(strict_types=1);

namespace Modules\Api\Shared\Broadcasting;

use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;

/**
 * The `activity` channel, on which every host's background work changes (`ActivityChanged`):
 * whoever may see every host may listen.
 */
class ActivityChannel
{
    public function join(User $user): bool
    {
        return $user->can('viewAny', Environment::class);
    }
}
