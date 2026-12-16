<?php

declare(strict_types=1);

use Domain\Applications\DataObjects\SuspendData;
use Domain\Pods\DataObjects\PodData;

it('gives a key lpod prints as null or leaves out its default', function (): void {
    $pod = PodData::from(['id' => null, 'name' => 'immich', 'status' => null, 'ports' => null, 'containers' => '3']);

    expect($pod->id)->toBeNull()
        ->and($pod->status)->toBe('unknown')
        ->and($pod->ports)->toBe([])
        ->and($pod->networks)->toBe([])
        ->and($pod->containers)->toBe(3)
        ->and($pod->created_at)->toBeNull();
});

it('builds the data objects nested in a payload', function (): void {
    $suspend = SuspendData::fromLpod(json_decode(lpodFixture('suspend-status'), true)['suspend']);

    expect($suspend->settings?->idle_command?->container)->toBe('hello-horizon')
        ->and($suspend->last?->action)->toBe('keep');
});
