<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Broadcast;
use Modules\Api\Environments\Broadcasting\EnvironmentChannel;
use Modules\Api\Shared\Broadcasting\ActivityChannel;
use Modules\Api\Users\Broadcasting\UserChannel;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Here you may register all of the event broadcasting channels that your
| application supports. The given channel authorization callbacks are
| used to check if an authenticated user can listen to the channel.
|
*/

Broadcast::channel('users.{user}', UserChannel::class);
Broadcast::channel('environments.{environment}.{topic}', EnvironmentChannel::class);
Broadcast::channel('activity', ActivityChannel::class);
