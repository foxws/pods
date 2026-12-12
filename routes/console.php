<?php

declare(strict_types=1);

use Domain\Applications\Commands\SyncCommand;
use Domain\Applications\Models\ApplicationInstall;
use Domain\Environments\Commands\VerifyCommand;
use Domain\Volumes\Commands\PruneExportsCommand;
use Illuminate\Auth\Console\ClearResetsCommand;
use Illuminate\Cache\Console\PruneStaleTagsCommand;
use Illuminate\Database\Console\PruneCommand;
use Illuminate\Support\Facades\Schedule;
use Laravel\Sanctum\Console\Commands\PruneExpired;
use Laravel\Telescope\Console\PruneCommand as PruneTelescopeCommand;

Schedule::command(PruneStaleTagsCommand::class)
    ->dailyAt('01:00');

Schedule::command(ClearResetsCommand::class)
    ->dailyAt('01:00');

Schedule::command(PruneExpired::class, ['--hours=24'])
    ->withoutOverlapping(10)
    ->dailyAt('01:00');

if (class_exists(PruneTelescopeCommand::class)) {
    Schedule::command(PruneTelescopeCommand::class, ['--hours=48'])
        ->withoutOverlapping(10)
        ->dailyAt('01:00');
}

Schedule::command(VerifyCommand::class)
    ->withoutOverlapping(10)
    ->dailyAt('01:00');

Schedule::command(SyncCommand::class)
    ->withoutOverlapping(10)
    ->dailyAt('01:00');

Schedule::command(PruneExportsCommand::class)
    ->withoutOverlapping(10)
    ->dailyAt('01:00');

Schedule::command(PruneCommand::class, ['--model' => [ApplicationInstall::class]])
    ->withoutOverlapping(10)
    ->dailyAt('01:00');
