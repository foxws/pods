<?php

declare(strict_types=1);

use Domain\Applications\Models\Installation;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Integrations\Ssh\HostResult;
use Integrations\Ssh\Testing\FakeHostRunner;

beforeEach(function () {
    $this->environment = Environment::factory()->create(['is_local' => true, 'last_seen_at' => null]);
});

/**
 * Pods' own release in Git: the files the host has, with the root pods.yml.
 */
function podsRelease(): FakeHostRunner
{
    $files = collect(json_decode(lpodFixture('app-files'), true)['files'])
        ->map(fn (array $file): array => ['name' => $file['name'], 'content' => $file['content']])
        ->all();

    return fakeLpod()->respond('quadlet fetch *', json_encode([
        'contract' => 1,
        'commit' => 'f3ee27e',
        'manifest' => file_get_contents(base_path('pods.yml')),
        'manifest_path' => 'pods.yml',
        'files' => $files,
    ]));
}

it('links Pods to the release install.sh installed, and marks the steps install.sh ran as done', function () {
    $this->environment->update(['last_seen_at' => now()]);
    User::factory()->create()->assignRole('super-admin');
    $lpod = podsRelease();

    $this->artisan('pods:source', ['--reference' => 'v2.11.0'])
        ->expectsOutputToContain('Linked Pods to v2.11.0.')
        ->assertSuccessful();

    $installation = $this->environment->installations()->sole();

    expect($installation)
        ->application->toBe('pods')
        ->repository->toBe('https://github.com/foxws/pods')
        ->reference->toBe('v2.11.0')
        ->path->toBe('containers/quadlets/production')
        ->and($installation->manifest()->suspend->idle_command->container)->toBe('pods-queue')
        ->and($installation->isChangedOutsidePods())->toBeFalse()
        ->and($installation->setup)->toHaveKeys(['connect', 'owner'])
        ->and(array_column($installation->setup, 'exit_code'))->toBe([0, 0]);
    $lpod->assertRan(['quadlet', 'fetch', 'https://github.com/foxws/pods', '--ref', 'v2.11.0', '--path', 'containers/quadlets/production', '--json']);
});

it('links the release Pods was built for, and leaves steps that aren\'t done', function () {
    podsRelease();

    $this->artisan('pods:source')->assertSuccessful();

    expect($this->environment->installations()->sole())
        ->reference->toBe(config('catalog.pods.reference'))
        ->setup->toBeNull();
});

it('moves the source to the new release on an update', function () {
    Installation::factory()->for($this->environment)->create([
        'application' => 'pods',
        'repository' => 'https://github.com/foxws/pods',
        'reference' => 'v2.10.0',
        'path' => 'containers/quadlets/production',
    ]);
    podsRelease();

    $this->artisan('pods:source', ['--reference' => 'v2.11.0'])->assertSuccessful();

    expect($this->environment->installations()->sole()->reference)->toBe('v2.11.0');
});

it('keeps a source linked by hand, such as a fork', function () {
    Installation::factory()->for($this->environment)->create([
        'application' => 'pods',
        'repository' => 'https://github.com/someone/pods',
        'reference' => 'main',
        'path' => 'containers/quadlets/production',
    ]);
    $lpod = podsRelease();

    $this->artisan('pods:source', ['--reference' => 'v2.11.0'])
        ->expectsOutputToContain('Pods keeps the source it was linked to')
        ->assertSuccessful();

    expect($this->environment->installations()->sole()->repository)->toBe('https://github.com/someone/pods');
    $lpod->assertNothingRan();
});

it('needs the local environment', function () {
    $this->environment->delete();
    $lpod = fakeLpod();

    $this->artisan('pods:source')
        ->expectsOutputToContain('run pods:install first')
        ->assertFailed();

    $lpod->assertNothingRan();
});

it('says why it couldn\'t read the release', function () {
    fakeLpod()->respond('quadlet fetch *', new HostResult(1, '', 'Repository not found'));

    $this->artisan('pods:source')
        ->expectsOutputToContain('Repository not found')
        ->assertFailed();

    expect($this->environment->installations()->exists())->toBeFalse();
});
