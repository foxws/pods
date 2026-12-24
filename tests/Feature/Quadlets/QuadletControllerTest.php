<?php

declare(strict_types=1);

use Domain\Applications\Enums\ApplicationTaskStatus;
use Domain\Applications\Jobs\InstallApplication;
use Domain\Applications\Models\ApplicationTask;
use Domain\Applications\Models\Installation;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Illuminate\Support\Facades\Bus;
use Integrations\Ssh\HostResult;
use Modules\Web\Applications\Controllers\ApplicationController;
use Modules\Web\Quadlets\Controllers\QuadletCheckController;
use Modules\Web\Quadlets\Controllers\QuadletController;
use Modules\Web\Quadlets\Controllers\QuadletFetchController;

beforeEach(function () {
    $this->owner = User::factory()->create()->assignRole('super-admin');
    $this->environment = Environment::factory()->create();
    $this->files = [
        ['name' => 'uptime-kuma.container', 'content' => "[Container]\nImage=docker.io/louislam/uptime-kuma:2\n"],
        ['name' => 'uptime-kuma-data.volume', 'content' => "[Volume]\n"],
    ];
});

it('installs the files as an application and starts it', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'uptime-kuma',
            'files' => $this->files,
            'start' => true,
        ])
        ->assertRedirect(action([ApplicationController::class, 'show'], [$this->environment, 'uptime-kuma']))
        ->assertInertiaFlash('type', 'success');

    $lpod->assertRan(fn (array $arguments, ?string $input) => $arguments === ['quadlet', 'install', 'uptime-kuma', '--start', '--stdin', '--json']
        && json_decode($input, true) === ['files' => $this->files]);
});

it('writes the drop-ins among the files next to their Quadlets before the units first start, and tracks them', function () {
    $lpod = fakeLpod();
    $dropIn = ['name' => 'uptime-kuma.container.d/memory.conf', 'content' => "[Container]\nMemory=1G\n"];

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'uptime-kuma',
            'files' => [...$this->files, $dropIn],
            'start' => true,
        ])
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('type', 'success');

    $calls = collect($lpod->recorded())->map(fn (array $call): string => implode(' ', $call['arguments']));

    expect($calls->filter(fn (string $call): bool => str_contains($call, 'install') || str_contains($call, 'files write') || str_contains($call, ' up '))->values()->all())->toBe([
        'quadlet install uptime-kuma --stdin --json',
        'uptime-kuma files write uptime-kuma.container.d/memory.conf --stdin --json',
        'uptime-kuma up --no-block --json',
    ]);
    $lpod->assertRan(fn (array $arguments, ?string $input) => $arguments[0] === 'quadlet' && $arguments[1] === 'install'
        && json_decode($input, true) === ['files' => $this->files]);
    $lpod->assertRan(fn (array $arguments, ?string $input) => ($arguments[3] ?? null) === $dropIn['name'] && $input === $dropIn['content']);
    expect($this->environment->installations()->sole()->checksums)->toHaveKey('uptime-kuma.container.d/memory.conf', hash('sha256', $dropIn['content']));
});

it('refuses a drop-in whose Quadlet is not among the files', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'uptime-kuma',
            'files' => [...$this->files, ['name' => 'uptime-kuma-db.container.d/memory.conf', 'content' => "[Container]\nMemory=1G\n"]],
        ])
        ->assertSessionHasErrors(['files.2.name' => 'uptime-kuma-db.container.d/memory.conf is a drop-in for uptime-kuma-db.container, which isn\'t among the files.']);

    $lpod->assertNothingRan();
});

it('keeps where the files came from, the pods.yml and a checksum of each file', function () {
    $this->travelTo('2026-11-17 10:00:00');
    fakeLpod();
    $manifest = "version: 1\nname: uptime-kuma\nlabel: Uptime Kuma\n";

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'uptime-kuma',
        'files' => $this->files,
        'source' => [
            'repository' => 'https://github.com/foxws/quadlets',
            'reference' => 'main',
            'path' => '/uptime-kuma/',
            'commit' => 'a41f9c2',
            'manifest' => $manifest,
            'manifest_path' => 'uptime-kuma',
        ],
    ])->assertSessionHasNoErrors();

    expect($this->environment->installations()->sole())
        ->application->toBe('uptime-kuma')
        ->repository->toBe('https://github.com/foxws/quadlets')
        ->reference->toBe('main')
        ->path->toBe('uptime-kuma')
        ->commit->toBe('a41f9c2')
        ->manifest->toBe($manifest)
        ->manifest_path->toBe('uptime-kuma')
        ->checksums->toBe([
            'uptime-kuma-data.volume' => hash('sha256', "[Volume]\n"),
            'uptime-kuma.container' => hash('sha256', "[Container]\nImage=docker.io/louislam/uptime-kuma:2\n"),
        ])
        ->installed_at->toDateTimeString()->toBe('2026-11-17 10:00:00');
});

it('starts over when an application is installed again from pasted files', function () {
    $installation = Installation::factory()->for($this->environment)->fromGit()
        ->create(['application' => 'uptime-kuma', 'changes' => ['modified' => ['uptime-kuma.container'], 'added' => [], 'removed' => []]]);
    fakeLpod();

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'uptime-kuma',
        'files' => $this->files,
        'replace' => true,
    ])->assertSessionHasNoErrors();

    expect($installation->refresh())
        ->repository->toBeNull()
        ->manifest->toBeNull()
        ->changes->toBeNull()
        ->checksums->toHaveKeys(['uptime-kuma.container', 'uptime-kuma-data.volume']);
});

it('only updates the checksum of a file edited in Pods', function () {
    $installation = Installation::factory()->for($this->environment)->fromGit()->withFiles([
        'uptime-kuma.container' => "[Container]\nImage=docker.io/louislam/uptime-kuma:1\n",
        'uptime-kuma-data.volume' => "[Volume]\n",
    ])->create([
        'application' => 'uptime-kuma',
        'changes' => ['modified' => ['uptime-kuma.container', 'uptime-kuma-data.volume'], 'added' => [], 'removed' => []],
    ]);
    fakeLpod();

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'uptime-kuma',
        'files' => [$this->files[0]],
        'start' => false,
        'replace' => true,
        'edit' => true,
    ])->assertSessionHasNoErrors();

    expect($installation->refresh())
        ->repository->toBe('https://github.com/foxws/quadlets')
        ->checksums->toBe([
            'uptime-kuma-data.volume' => hash('sha256', "[Volume]\n"),
            'uptime-kuma.container' => hash('sha256', $this->files[0]['content']),
        ])
        ->changes->toBe(['modified' => ['uptime-kuma-data.volume'], 'added' => [], 'removed' => []]);
});

it('restarts the application after an edit when asked, and says when only the restart failed', function (?HostResult $restart, string $type, string $title) {
    $lpod = fakeLpod();

    if ($restart !== null) {
        $lpod->respond('uptime-kuma restart --no-block --json', $restart);
    }

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'uptime-kuma',
        'files' => [$this->files[0]],
        'start' => false,
        'replace' => true,
        'edit' => true,
        'restart' => true,
    ])
        ->assertInertiaFlash('type', $type)
        ->assertInertiaFlash('title', $title);

    $lpod->assertRan(['quadlet', 'install', 'uptime-kuma', '--replace', '--stdin', '--json']);
    $commands = collect($lpod->recorded())->pluck('arguments');
    expect($commands->search(['uptime-kuma', 'restart', '--no-block', '--json']))
        ->toBeGreaterThan($commands->search(['quadlet', 'install', 'uptime-kuma', '--replace', '--stdin', '--json']));
})->with([
    'restarted' => [null, 'success', 'uptime-kuma saved'],
    'the restart failed' => [new HostResult(1, '', 'Unit uptime-kuma.service not found.'), 'error', 'uptime-kuma saved, but it didn\'t restart'],
]);

it('only restarts for an edit', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'uptime-kuma',
        'files' => $this->files,
        'start' => false,
        'restart' => true,
    ])->assertInertiaFlash('title', 'uptime-kuma installed');

    expect(collect($lpod->recorded())->pluck('arguments')->contains(['uptime-kuma', 'restart', '--no-block', '--json']))->toBeFalse();
});

it('does not start tracking an application by editing one of its files', function () {
    fakeLpod();

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'uptime-kuma',
        'files' => [$this->files[0]],
        'replace' => true,
        'edit' => true,
    ])->assertSessionHasNoErrors();

    expect(Installation::query()->count())->toBe(0);
});

it('refuses a source whose pods.yml Pods cannot read', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'uptime-kuma',
        'files' => $this->files,
        'source' => ['repository' => 'https://github.com/foxws/quadlets', 'reference' => 'main', 'manifest' => "version: 2\n"],
    ])->assertSessionHasErrors('source.manifest');

    $lpod->assertNothingRan();
});

it('does not track an application that could not be installed', function () {
    fakeLpod()->respond('quadlet install *', new HostResult(1, '', 'uptime-kuma.container already exists'));

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'uptime-kuma',
        'files' => $this->files,
    ])->assertInertiaFlash('type', 'error');

    expect(Installation::query()->count())->toBe(0);
});

it('creates the secrets the files need before installing, with the values on stdin only', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'nextcloud',
        'files' => $this->files,
        'secrets' => [['name' => 'nextcloud-db-password', 'driver' => 'file', 'value' => 'correct horse battery staple']],
    ]);

    $calls = collect($lpod->recorded())->pluck('arguments')->map(fn (array $arguments) => $arguments[0].' '.$arguments[1]);

    expect($calls->all())->toBe(['secret create', 'quadlet install']);
    $lpod->assertRan(fn (array $arguments, ?string $input) => $arguments[0] === 'secret' && $input === 'correct horse battery staple');

    foreach ($lpod->recorded() as $call) {
        expect(implode(' ', $call['arguments']))->not->toContain('correct horse');
    }
});

it('fills secrets in from a key of an entered .env file', function () {
    $lpod = fakeLpod();
    $env = "APP_NAME=hello\nDB_PASSWORD=\"correct horse # battery\"\nDB_USERNAME=\${APP_NAME}\n";

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'hello',
        'files' => $this->files,
        'secrets' => [['name' => 'hello-env', 'driver' => 'file', 'value' => $env]],
        'derived_secrets' => [
            ['name' => 'hello-pgsql-password', 'from' => 'hello-env', 'key' => 'DB_PASSWORD'],
            ['name' => 'hello-pgsql-user', 'from' => 'hello-env', 'key' => 'DB_USERNAME'],
        ],
    ])->assertSessionHasNoErrors();

    $created = collect($lpod->recorded())
        ->filter(fn (array $call) => $call['arguments'][0] === 'secret')
        ->mapWithKeys(fn (array $call) => [$call['arguments'][2] => $call['input']]);

    expect($created->all())->toBe([
        'hello-env' => $env,
        'hello-pgsql-password' => 'correct horse # battery',
        'hello-pgsql-user' => 'hello',
    ]);

    foreach ($lpod->recorded() as $call) {
        expect(implode(' ', $call['arguments']))->not->toContain('correct horse');
    }
});

it('refuses to fill a secret in when the .env file lacks its key', function (array $derived, string $field) {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'hello',
            'files' => $this->files,
            'secrets' => [
                ['name' => 'hello-env', 'driver' => 'file', 'value' => "DB_PASSWORD=secret-value\nDB_HOST=\n"],
                ['name' => 'hello-typesense-api-key', 'driver' => 'file', 'value' => 'typed-by-hand'],
            ],
            'derived_secrets' => [$derived],
        ])
        ->assertSessionHasErrors($field);

    expect(session('errors')->first($field))->not->toContain('secret-value');
    $lpod->assertNothingRan();
})->with([
    'missing key' => [['name' => 'hello-pgsql-user', 'from' => 'hello-env', 'key' => 'DB_USERNAME'], 'derived_secrets.0.key'],
    'empty key' => [['name' => 'hello-pgsql-host', 'from' => 'hello-env', 'key' => 'DB_HOST'], 'derived_secrets.0.key'],
    'source not entered' => [['name' => 'hello-pgsql-user', 'from' => 'other-env', 'key' => 'DB_USERNAME'], 'derived_secrets.0.from'],
    'value entered too' => [['name' => 'hello-typesense-api-key', 'from' => 'hello-env', 'key' => 'DB_PASSWORD'], 'derived_secrets.0.name'],
]);

it('refuses a source that is not a valid .env file without echoing it', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'hello',
            'files' => $this->files,
            'secrets' => [['name' => 'hello-env', 'driver' => 'file', 'value' => "DB_PASSWORD=has secret-value spaces\n"]],
            'derived_secrets' => [['name' => 'hello-pgsql-password', 'from' => 'hello-env', 'key' => 'DB_PASSWORD']],
        ])
        ->assertSessionHasErrors('derived_secrets.0.from');

    expect(session('errors')->first('derived_secrets.0.from'))->not->toContain('secret-value');
    $lpod->assertNothingRan();
});

it('does not keep secret values as old input after a failed validation', function () {
    fakeLpod();

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => '--bad',
            'files' => $this->files,
            'secrets' => [['name' => 'db', 'driver' => 'file', 'value' => 'super-secret-value']],
        ])
        ->assertSessionHasErrors('application');

    expect(session()->getOldInput('secrets'))->toBeNull();
});

it('stays on the page when the install fails', function () {
    fakeLpod()->respond('quadlet install *', new HostResult(1, '', 'Error: unsupported key Imagee'));

    $this->actingAs($this->owner)
        ->from('/install')
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'uptime-kuma',
            'files' => $this->files,
        ])
        ->assertRedirect('/install')
        ->assertInertiaFlash('type', 'error');
});

it('rejects file names that are not plain quadlet files', function (string $name) {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'uptime-kuma',
            'files' => [['name' => $name, 'content' => "[Container]\n"]],
        ])
        ->assertSessionHasErrors('files.0.name');

    $lpod->assertNothingRan();
})->with([
    'path traversal' => '../../.bashrc',
    'nested path' => 'systemd/evil.container',
    'unknown extension' => 'install.sh',
    'option-like' => '--replace.container',
    'a drop-in folder nested deeper' => 'uptime-kuma.container.d/extra/memory.conf',
    'a local drop-in, which belongs to the host' => 'uptime-kuma.container.d/memory.local.conf',
    'a drop-in of lpod\'s own' => 'uptime-kuma.container.d/lpod-secret-db.conf',
]);

it('checks files with a dry run and gives the result as json', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->postJson(action(QuadletCheckController::class, $this->environment), ['files' => $this->files])
        ->assertOk()
        ->assertExactJson(['data' => [
            'valid' => true,
            'errors' => [],
            'units' => ['uptime-kuma.service'],
            'host_access' => [
                ['file' => 'uptime-kuma.container', 'kind' => 'bind', 'key' => 'Volume', 'value' => '%h/uptime-kuma:/app/data:Z'],
                ['file' => 'uptime-kuma.container', 'kind' => 'device', 'key' => 'AddDevice', 'value' => '/dev/dri'],
            ],
        ], 'error' => null]);

    $lpod->assertRan(fn (array $arguments, ?string $input) => $arguments === ['quadlet', 'check', '--stdin', '--json']
        && json_decode($input, true) === ['files' => $this->files]);
});

it('checks drop-ins along with their Quadlets, and gives what they reach on the host', function () {
    $this->environment->update(['facts' => ['lpod' => '4.12.0']]);
    $access = ['file' => 'uptime-kuma.container.d/host.conf', 'kind' => 'command', 'key' => 'ExecStartPre', 'value' => '/usr/bin/true'];
    $lpod = fakeLpod()->respond('quadlet check --stdin --json', json_encode([
        'contract' => 1, 'valid' => true, 'errors' => [], 'units' => ['uptime-kuma.service'], 'host_access' => [$access],
    ]));
    $files = [...$this->files, ['name' => 'uptime-kuma.container.d/host.conf', 'content' => "[Service]\nExecStartPre=/usr/bin/true\n"]];

    $this->actingAs($this->owner)
        ->postJson(action(QuadletCheckController::class, $this->environment), ['files' => $files])
        ->assertOk()
        ->assertJsonPath('data.host_access', [$access]);

    $lpod->assertRan(fn (array $arguments, ?string $input) => $arguments === ['quadlet', 'check', '--stdin', '--json']
        && json_decode($input, true) === ['files' => $files]);
});

it('gives the errors of an invalid file', function () {
    fakeLpod()->respond('quadlet check --stdin --json', lpodFixture('quadlet-check-invalid'));

    $this->actingAs($this->owner)
        ->postJson(action(QuadletCheckController::class, $this->environment), ['files' => $this->files])
        ->assertOk()
        ->assertJsonPath('data.valid', false)
        ->assertJsonPath('data.errors.0', "uptime-kuma.container: unsupported key 'Imagee' in group 'Container'");
});

it('fetches the files of a git repository', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://codeberg.org/foxws/quadlets.git',
            'reference' => 'main',
            'path' => 'nextcloud/',
        ])
        ->assertOk()
        ->assertJsonPath('data.commit', 'a41f9c2')
        ->assertJsonCount(6, 'data.files')
        ->assertJsonPath('data.files.2.name', 'nextcloud-app.container.d/memory.conf');

    $lpod->assertRan(['quadlet', 'fetch', 'https://codeberg.org/foxws/quadlets.git', '--ref', 'main', '--path', 'nextcloud', '--json']);
});

it('returns no manifest for a repository without pods.yml', function () {
    fakeLpod();

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://codeberg.org/foxws/quadlets.git',
            'reference' => 'main',
        ])
        ->assertOk()
        ->assertJsonPath('data.manifest', null)
        ->assertJsonPath('data.manifest_error', null);
});

it('reads the sources and secrets of the repository pods.yml', function () {
    fakeLpod()->respond('quadlet fetch *', new HostResult(0, lpodFixture('quadlet-fetch-manifest'), ''));

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://codeberg.org/foxws/quadlets.git',
            'reference' => 'main',
        ])
        ->assertOk()
        ->assertJsonPath('data.manifest.name', 'nextcloud')
        ->assertJsonPath('data.manifest.sources.0', ['name' => 'stable', 'path' => 'nextcloud', 'description' => 'Nextcloud with PostgreSQL'])
        ->assertJsonPath('data.manifest.secrets.1', [
            'name' => 'nextcloud-db-password',
            'description' => 'Password of the database user',
            'format' => 'text',
            'generate' => true,
            'from' => null,
            'key' => null,
        ])
        ->assertJsonPath('data.manifest_error', null);
});

it('fills secrets in from a dotenv secret of the manifest', function () {
    $manifest = "secrets:\n  app-env:\n    format: dotenv\n  app-db-password:\n    from: app-env\n    key: DB_PASSWORD\n";
    fakeLpod()->respond('quadlet fetch *', new HostResult(0, json_encode(['contract' => 1, 'commit' => 'a41f9c2', 'manifest' => $manifest, 'files' => []]), ''));

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://codeberg.org/foxws/quadlets.git',
            'reference' => 'main',
        ])
        ->assertOk()
        ->assertJsonPath('data.manifest.secrets.0.format', 'dotenv')
        ->assertJsonPath('data.manifest.secrets.1.from', 'app-env')
        ->assertJsonPath('data.manifest.secrets.1.key', 'DB_PASSWORD');
});

it('still returns the files when pods.yml is invalid', function (string $manifest, string $error) {
    fakeLpod()->respond('quadlet fetch *', new HostResult(0, json_encode([
        ...json_decode(lpodFixture('quadlet-fetch'), true),
        'manifest' => $manifest,
    ]), ''));

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://codeberg.org/foxws/quadlets.git',
            'reference' => 'main',
        ])
        ->assertOk()
        ->assertJsonCount(6, 'data.files')
        ->assertJsonPath('data.manifest', null)
        ->assertJsonPath('data.manifest_error', fn (string $message) => str_contains($message, $error));
})->with([
    'not yaml' => ["name: [unclosed\n", 'pods.yml is ignored'],
    'newer version' => ["version: 2\n", "it's version 2, but Pods reads version 1"],
    'path traversal' => ["sources:\n  evil:\n    path: ../../etc\n", 'sources.evil.path'],
    'invalid secret name' => ["secrets:\n  '--rm':\n    description: x\n", 'isn\'t a valid secret name'],
    'from a plain secret' => ["secrets:\n  app-env: {}\n  db:\n    from: app-env\n    key: DB_PASSWORD\n", "which isn't a secret with format: dotenv"],
]);

it('rejects repositories and references that are not plain', function (array $input, string $field) {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://codeberg.org/foxws/quadlets.git',
            'reference' => 'main',
            ...$input,
        ])
        ->assertJsonValidationErrors($field);

    $lpod->assertNothingRan();
})->with([
    'local path' => [['repository' => '/etc'], 'repository'],
    'ext transport' => [['repository' => 'ext::sh -c reboot'], 'repository'],
    'option-like reference' => [['reference' => '--upload-pack=reboot'], 'reference'],
    'path traversal' => [['path' => '../../'], 'path'],
]);

it('forbids users who are not the owner', function () {
    $lpod = fakeLpod();

    $this->actingAs(User::factory()->create())
        ->post(action([QuadletController::class, 'store'], $this->environment), ['application' => 'uptime-kuma', 'files' => $this->files])
        ->assertForbidden();

    // Someone else, with a session of their own
    $this->flushSession();
    $this->actingAs(User::factory()->create())
        ->postJson(action(QuadletCheckController::class, $this->environment), ['files' => $this->files])
        ->assertForbidden();

    $lpod->assertNothingRan();
});

it('resolves the sources of an application pods.yml relative to its directory', function () {
    $payload = json_decode(lpodFixture('quadlet-catalog'), true);

    fakeLpod()->respond('quadlet fetch *', new HostResult(0, json_encode([
        'contract' => 1,
        'commit' => '5e0b7d1',
        'manifest' => $payload['applications'][1]['manifest'],
        'manifest_path' => 'mariadb',
        'files' => [['name' => 'mariadb.container', 'content' => "[Container]\nImage=docker.io/library/mariadb:11.8\n"]],
    ]), ''));

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://github.com/foxws/quadlets',
            'reference' => 'main',
            'path' => 'mariadb/production',
        ])
        ->assertOk()
        ->assertJsonPath('data.manifest.directory', 'mariadb')
        ->assertJsonPath('data.manifest.label', 'MariaDB')
        ->assertJsonPath('data.manifest.sources.0.path', 'mariadb/production')
        ->assertJsonPath('data.manifest.sources.1.path', 'mariadb/development');
});

it('sets up the timers its pods.yml names after the install', function () {
    $lpod = fakeLpod();
    $manifest = "version: 1\nname: nextcloud\ntimers:\n  cron:\n    container: nextcloud-cron\n    on_calendar: hourly\n    persistent: true\n    randomized_delay_sec: 5min\n    timeout_start_sec: infinity\n";

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'nextcloud',
        'files' => $this->files,
        'source' => ['repository' => 'https://github.com/foxws/quadlets', 'reference' => 'main', 'path' => 'nextcloud', 'commit' => 'a41f9c2', 'manifest' => $manifest, 'manifest_path' => ''],
    ])->assertInertiaFlash('type', 'success');

    $lpod->assertRan(fn (array $arguments, ?string $input) => $arguments === ['nextcloud', 'timers', 'set', '--stdin', '--json']
        && json_decode($input, true) === ['timers' => [[
            'name' => 'cron',
            'container' => 'nextcloud-cron',
            'on_calendar' => ['hourly'],
            'persistent' => true,
            'randomized_delay_sec' => '5min',
            'timeout_start_sec' => 'infinity',
        ]]]);
    expect(collect($lpod->recorded())->pluck('arguments')->search(['quadlet', 'install', 'nextcloud', '--start', '--stdin', '--json']))
        ->toBeLessThan(collect($lpod->recorded())->pluck('arguments')->search(['nextcloud', 'timers', 'set', '--stdin', '--json']));
});

it('gives lpod a timer\'s container without .container when pods.yml names it with one', function () {
    $lpod = fakeLpod();
    $manifest = "version: 1\nname: nextcloud\ntimers:\n  cron:\n    container: nextcloud-cron.container\n    on_calendar: hourly\n";

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'nextcloud',
        'files' => $this->files,
        'source' => ['repository' => 'https://github.com/foxws/quadlets', 'reference' => 'main', 'path' => 'nextcloud', 'commit' => 'a41f9c2', 'manifest' => $manifest, 'manifest_path' => ''],
    ])->assertInertiaFlash('type', 'success');

    $lpod->assertRan(fn (array $arguments, ?string $input) => $arguments === ['nextcloud', 'timers', 'set', '--stdin', '--json']
        && json_decode($input, true)['timers'][0]['container'] === 'nextcloud-cron');
});

it('leaves timers alone when neither pods.yml names any', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'uptime-kuma',
        'files' => $this->files,
    ])->assertInertiaFlash('type', 'success');

    expect(collect($lpod->recorded())->pluck('arguments')->contains(fn (array $arguments): bool => ($arguments[1] ?? null) === 'timers'))->toBeFalse();
});

it('removes the timers of the previous pods.yml when the new one names none', function () {
    $lpod = fakeLpod();
    Installation::factory()->for($this->environment)->create([
        'application' => 'uptime-kuma',
        'manifest' => "version: 1\ntimers:\n  backup:\n    container: uptime-kuma\n    on_calendar: daily\n",
    ]);

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'uptime-kuma',
        'files' => $this->files,
        'replace' => true,
    ])->assertInertiaFlash('type', 'success');

    $lpod->assertRan(fn (array $arguments, ?string $input) => $arguments === ['uptime-kuma', 'timers', 'set', '--stdin', '--json']
        && json_decode($input, true) === ['timers' => []]);
});

it('says when the timers could not be set up, but keeps the install', function () {
    fakeLpod()->respond('* timers set --stdin --json', new HostResult(1, '', 'nextcloud-cron isn\'t a container Quadlet of nextcloud.'));

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'nextcloud',
        'files' => $this->files,
        'source' => ['repository' => 'https://github.com/foxws/quadlets', 'reference' => 'main', 'path' => '', 'commit' => 'a41f9c2', 'manifest' => "timers:\n  cron:\n    container: nextcloud-cron\n    on_calendar: hourly\n", 'manifest_path' => ''],
    ])
        ->assertRedirect(action([ApplicationController::class, 'show'], [$this->environment, 'nextcloud']))
        ->assertInertiaFlash('type', 'error')
        ->assertInertiaFlash('title', 'nextcloud installed, but its timers weren\'t set up');

    expect($this->environment->installations()->sole()->application)->toBe('nextcloud');
});

it('refuses a pods.yml with timers lpod could not set up', function (string $manifest, string $error) {
    fakeLpod()->respond('quadlet fetch *', new HostResult(0, json_encode([...json_decode(lpodFixture('quadlet-fetch'), true), 'manifest' => $manifest]), ''));

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://github.com/foxws/quadlets',
            'reference' => 'main',
        ])
        ->assertOk()
        ->assertJsonPath('data.manifest', null)
        ->assertJsonPath('data.manifest_error', fn (string $message) => str_contains($message, $error));
})->with([
    'invalid name' => ["timers:\n  Cron:\n    container: nextcloud-cron\n    on_calendar: hourly\n", 'isn\'t a valid timer name'],
    'the idle check' => ["timers:\n  idle:\n    container: nextcloud-cron\n    on_calendar: hourly\n", 'isn\'t a valid timer name'],
    'suspend\'s own timer' => ["timers:\n  suspend:\n    container: nextcloud-cron\n    on_calendar: hourly\n", 'isn\'t a valid timer name'],
    'no schedule' => ["timers:\n  cron:\n    container: nextcloud-cron\n", 'timers.cron.on_calendar'],
    'empty schedule list' => ["timers:\n  cron:\n    container: nextcloud-cron\n    on_calendar: []\n", 'timers.cron.on_calendar'],
    'two lines' => ["timers:\n  cron:\n    container: nextcloud-cron\n    on_calendar: \"hourly\\nOnBootSec=1\"\n", 'isn\'t a calendar event'],
    'one container twice' => ["timers:\n  a:\n    container: nextcloud-cron\n    on_calendar: hourly\n  b:\n    container: nextcloud-cron\n    on_calendar: daily\n", 'timers.a.container'],
    'invalid timeout' => ["timers:\n  cron:\n    container: nextcloud-cron\n    on_calendar: hourly\n    timeout_start_sec: forever\n", 'timers.cron.timeout_start_sec'],
]);

it('reads the background containers a pods.yml lets pause when it is quiet', function (string $suspend, array $expected) {
    fakeLpod()->respond('quadlet fetch *', new HostResult(0, json_encode([...json_decode(lpodFixture('quadlet-fetch'), true), 'manifest' => $suspend]), ''));

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://github.com/foxws/quadlets',
            'reference' => 'main',
        ])
        ->assertOk()
        ->assertJsonPath('data.manifest.suspend', $expected)
        ->assertJsonPath('data.manifest_error', null);
})->with([
    'with an idle command' => [
        "suspend:\n  containers: [shop-horizon, shop-vite]\n  after: 1h 30min\n  idle_command:\n    container: shop-horizon\n    command: php artisan podman:idle\n",
        ['containers' => ['shop-horizon', 'shop-vite'], 'after' => '1h 30min', 'idle_command' => ['container' => 'shop-horizon', 'command' => 'php artisan podman:idle']],
    ],
    'without a quiet time' => [
        "suspend:\n  containers: [shop-vite]\n",
        ['containers' => ['shop-vite'], 'after' => '15min', 'idle_command' => null],
    ],
]);

it('still reads a pods.yml from Pods 1.x, without its on-demand settings', function () {
    $manifest = "ondemand:\n  port: 8000\n  workers: [shop-horizon]\nroutes:\n  app:\n    upstream: systemd-shop:8000\n";
    fakeLpod()->respond('quadlet fetch *', new HostResult(0, json_encode([...json_decode(lpodFixture('quadlet-fetch'), true), 'manifest' => $manifest]), ''));

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://github.com/foxws/quadlets',
            'reference' => 'main',
        ])
        ->assertOk()
        ->assertJsonPath('data.manifest.routes.0.upstream', 'systemd-shop:8000')
        ->assertJsonPath('data.manifest.suspend', null)
        ->assertJsonMissingPath('data.manifest.ondemand')
        ->assertJsonPath('data.manifest_error', null);
});

it('reads whether a pods.yml has it start after installing', function (string $manifest, ?bool $start, ?string $error) {
    fakeLpod()->respond('quadlet fetch *', new HostResult(0, json_encode([...json_decode(lpodFixture('quadlet-fetch'), true), 'manifest' => $manifest]), ''));

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://github.com/foxws/quadlets',
            'reference' => 'main',
        ])
        ->assertOk()
        ->assertJsonPath('data.manifest.start', $start)
        ->assertJsonPath('data.manifest_error', fn (?string $message) => $error === null ? $message === null : str_contains((string) $message, $error));
})->with([
    'by default' => ["name: shop\n", true, null],
    'not started' => ["start: false\n", false, null],
    'not a boolean' => ["start: later\n", null, 'start'],
]);

it('refuses a pods.yml with a suspend block lpod would refuse', function (string $suspend, string $error) {
    fakeLpod()->respond('quadlet fetch *', new HostResult(0, json_encode([...json_decode(lpodFixture('quadlet-fetch'), true), 'manifest' => "suspend:\n{$suspend}"]), ''));

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://github.com/foxws/quadlets',
            'reference' => 'main',
        ])
        ->assertOk()
        ->assertJsonPath('data.manifest', null)
        ->assertJsonPath('data.manifest_error', fn (string $message) => str_contains($message, $error));
})->with([
    'no containers' => ["  after: 15min\n", 'suspend.containers'],
    'an empty list of containers' => ["  containers: []\n", 'suspend.containers'],
    'more than 20 containers' => ['  containers: ['.implode(', ', array_map(fn (int $number): string => "worker-{$number}", range(1, 21)))."]\n", 'suspend.containers'],
    'a container twice' => ["  containers: [shop-vite, shop-vite]\n", 'suspend.containers.0'],
    'a container that is no Quadlet name' => ["  containers: ['-rm']\n", 'suspend.containers.0'],
    'a quiet time under a minute' => ["  containers: [shop-vite]\n  after: 30s\n", 'suspend.after'],
    'a quiet time over 30 days' => ["  containers: [shop-vite]\n  after: 31d\n", 'suspend.after'],
    'a quiet time without a unit' => ["  containers: [shop-vite]\n  after: 900\n", 'suspend.after'],
    'a quiet time written together' => ["  containers: [shop-vite]\n  after: 1h30min\n", 'suspend.after'],
    'an idle command without a command' => ["  containers: [shop-vite]\n  idle_command:\n    container: shop-horizon\n", 'suspend.idle command.command'],
    'an empty idle command' => ["  containers: [shop-vite]\n  idle_command: {}\n", 'suspend.idle command.container'],
    'an idle command of two lines' => ["  containers: [shop-vite]\n  idle_command:\n    container: shop-horizon\n    command: \"true\\nreboot\"\n", 'suspend.idle command.command'],
]);

it('refuses a repository with credentials in its URL', function (string $repository) {
    $lpod = fakeLpod();
    $error = 'Leave credentials out of the URL.';

    $this->actingAs($this->owner)
        ->post(action(QuadletFetchController::class, $this->environment), ['repository' => $repository, 'reference' => 'main'])
        ->assertInvalid(['repository' => $error]);

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'uptime-kuma',
            'files' => $this->files,
            'source' => ['repository' => $repository, 'reference' => 'main'],
        ])
        ->assertInvalid(['source.repository' => $error]);

    expect($lpod->recorded())->toBeEmpty();
})->with([
    'a token' => 'https://token@example.com/apps',
    'a password over SSH' => 'ssh://git:password@example.com/apps',
]);

/**
 * A development setup that mounts its checkout, and builds its image from it.
 *
 * @return array{manifest: string, files: list<array{name: string, content: string}>}
 */
function checkoutSource(): array
{
    return [
        'manifest' => "volumes:\n  stry-dev-source:\n    label: Checkout\n    description: Your checkout of stry\n    build: stry-dev\n  stry-dev-data: {}\n",
        'files' => [
            ['name' => 'stry-dev.container', 'content' => "[Container]\nImage=stry-dev.build\nVolume=stry-dev-source.volume:/app\n"],
            ['name' => 'stry-dev-source.volume', 'content' => "[Volume]\nType=none\nOptions=bind\nDevice=%h/projects/stry\n"],
            ['name' => 'stry-dev-data.volume', 'content' => "[Volume]\n"],
            ['name' => 'stry-dev.build', 'content' => "[Build]\nImageTag=localhost/stry-dev:latest\nSetWorkingDirectory=%h/projects/stry\nFile=%h/projects/stry/containers/Containerfile\n"],
        ],
    ];
}

it('asks for the folder of each bind volume its pods.yml names', function () {
    fakeLpod()->respond('quadlet fetch *', new HostResult(0, json_encode(['contract' => 1, 'commit' => 'a41f9c2', ...checkoutSource()]), ''));

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://github.com/foxws/stry',
            'reference' => 'main',
        ])
        ->assertOk()
        ->assertJsonPath('data.manifest.volumes.0', ['name' => 'stry-dev-source', 'label' => 'Checkout', 'description' => 'Your checkout of stry', 'build' => 'stry-dev', 'follows' => null])
        ->assertJsonPath('data.folders', [[
            'volume' => 'stry-dev-source',
            'label' => 'Checkout',
            'description' => 'Your checkout of stry',
            'folder' => '%h/projects/stry',
            'build' => 'stry-dev',
            'current' => null,
            'overridden_by' => null,
            'follows' => null,
        ]]);
});

it('refuses a pods.yml with a volume that is no Quadlet name', function () {
    fakeLpod()->respond('quadlet fetch *', new HostResult(0, json_encode([...json_decode(lpodFixture('quadlet-fetch'), true), 'manifest' => "volumes:\n  '-rm': {}\n"]), ''));

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://github.com/foxws/quadlets',
            'reference' => 'main',
        ])
        ->assertOk()
        ->assertJsonPath('data.manifest', null)
        ->assertJsonPath('data.manifest_error', fn (string $message) => str_contains($message, "isn't a valid volume name"));
});

it('moves a bind volume and its build to another folder before the units first start', function () {
    $lpod = fakeLpod();
    $source = checkoutSource();

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'stry-dev',
            'files' => $source['files'],
            'source' => ['repository' => 'https://github.com/foxws/stry', 'reference' => 'main', 'manifest' => $source['manifest']],
            'volumes' => [['name' => 'stry-dev-source', 'folder' => '~/Code/stry/']],
        ])
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('type', 'success');

    $calls = collect($lpod->recorded())->map(fn (array $call): string => implode(' ', $call['arguments']));

    expect($calls->filter(fn (string $call): bool => str_contains($call, 'install') || str_contains($call, 'files write') || str_contains($call, ' up '))->values()->all())->toBe([
        'quadlet install stry-dev --stdin --json',
        'stry-dev files write stry-dev-source.volume.d/folder.local.conf --stdin --json',
        'stry-dev files write stry-dev.build.d/folder.local.conf --stdin --json',
        'stry-dev up --no-block --json',
    ]);

    $lpod->assertRan(fn (array $arguments, ?string $input) => ($arguments[3] ?? null) === 'stry-dev-source.volume.d/folder.local.conf'
        && $input === "# Written by Pods: the folder chosen for stry-dev-source when installing.\n[Volume]\nDevice=%h/Code/stry\n");
    $lpod->assertRan(fn (array $arguments, ?string $input) => ($arguments[3] ?? null) === 'stry-dev.build.d/folder.local.conf'
        && $input === "# Written by Pods: the folder chosen for stry-dev-source when installing.\n[Build]\nSetWorkingDirectory=%h/Code/stry\nFile=%h/Code/stry/containers/Containerfile\n");

    expect($this->environment->installations()->sole()->checksums)->not->toHaveKey('stry-dev-source.volume.d/folder.local.conf');
});

it('writes no drop-in for the folder the Quadlet has already', function () {
    $lpod = fakeLpod();
    $source = checkoutSource();

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'stry-dev',
            'files' => $source['files'],
            'source' => ['repository' => 'https://github.com/foxws/stry', 'reference' => 'main', 'manifest' => $source['manifest']],
            'volumes' => [['name' => 'stry-dev-source', 'folder' => '%h/projects/stry']],
        ])
        ->assertSessionHasNoErrors();

    $lpod->assertRan(['quadlet', 'install', 'stry-dev', '--start', '--stdin', '--json']);
    expect(collect($lpod->recorded())->pluck('arguments')->contains(fn (array $arguments): bool => in_array('write', $arguments, true)))->toBeFalse();
});

it('refuses a folder for a volume the pods.yml does not ask about, or that is no folder', function (array $volume, string $field) {
    $lpod = fakeLpod();
    $source = checkoutSource();

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'stry-dev',
            'files' => $source['files'],
            'source' => ['repository' => 'https://github.com/foxws/stry', 'reference' => 'main', 'manifest' => $source['manifest']],
            'volumes' => [$volume],
        ])
        ->assertSessionHasErrors($field);

    $lpod->assertNothingRan();
})->with([
    'a named volume' => [['name' => 'stry-dev-data', 'folder' => '%h/data'], 'volumes.0.name'],
    'a volume the pods.yml does not name' => [['name' => 'stry-dev', 'folder' => '%h/data'], 'volumes.0.name'],
    'a relative folder' => [['name' => 'stry-dev-source', 'folder' => 'Code/stry'], 'volumes.0.folder'],
    'a folder out of its parent' => [['name' => 'stry-dev-source', 'folder' => '%h/../etc'], 'volumes.0.folder'],
    'another specifier' => [['name' => 'stry-dev-source', 'folder' => '%t/stry'], 'volumes.0.folder'],
    'a new line' => [['name' => 'stry-dev-source', 'folder' => "%h/stry\nExec=reboot"], 'volumes.0.folder'],
]);

/**
 * A development setup whose library is a folder in the checkout, and follows it.
 *
 * @return array{manifest: string, files: list<array{name: string, content: string}>}
 */
function followingSource(string $videos = '%h/projects/stry/storage/videos'): array
{
    return [
        'manifest' => "volumes:\n  stry-dev-source: {}\n  stry-dev-videos:\n    follows: stry-dev-source\n",
        'files' => [
            ['name' => 'stry-dev.container', 'content' => "[Container]\nImage=localhost/stry-dev\n"],
            ['name' => 'stry-dev-source.volume', 'content' => "[Volume]\nType=none\nOptions=bind\nDevice=%h/projects/stry\n"],
            ['name' => 'stry-dev-videos.volume', 'content' => "[Volume]\nType=none\nOptions=bind\nDevice={$videos}\n"],
        ],
    ];
}

it('moves a volume that follows another along to the same place in the new folder, unless a folder is entered for it', function (array $volumes, string $videos, ?string $expected) {
    $lpod = fakeLpod();
    $source = followingSource($videos);

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'stry-dev',
            'files' => $source['files'],
            'source' => ['repository' => 'https://github.com/francoism90/stry', 'reference' => 'main', 'manifest' => $source['manifest']],
            'volumes' => [['name' => 'stry-dev-source', 'folder' => '~/Code/stry'], ...$volumes],
        ])
        ->assertSessionHasNoErrors();

    $written = collect($lpod->recorded())
        ->filter(fn (array $call): bool => ($call['arguments'][3] ?? null) === 'stry-dev-videos.volume.d/folder.local.conf')
        ->pluck('input')
        ->first();

    expect($written)->toBe($expected === null ? null : "# Written by Pods: the folder chosen for stry-dev-videos when installing.\n[Volume]\nDevice={$expected}\n");
})->with([
    'inside the folder it follows' => [[], '%h/projects/stry/storage/videos', '%h/Code/stry/storage/videos'],
    'with a folder of its own' => [[['name' => 'stry-dev-videos', 'folder' => '/srv/videos']], '%h/projects/stry/storage/videos', '/srv/videos'],
    'outside the folder it follows' => [[], '/srv/videos', null],
]);

it('refuses a pods.yml whose volume follows one it cannot follow', function (string $volumes) {
    fakeLpod()->respond('quadlet fetch *', new HostResult(0, json_encode([...json_decode(lpodFixture('quadlet-fetch'), true), 'manifest' => "volumes:\n{$volumes}"]), ''));

    $this->actingAs($this->owner)
        ->postJson(action(QuadletFetchController::class, $this->environment), [
            'repository' => 'https://github.com/foxws/quadlets',
            'reference' => 'main',
        ])
        ->assertOk()
        ->assertJsonPath('data.manifest', null)
        ->assertJsonPath('data.manifest_error', fn (string $message) => str_contains($message, 'which must be another of the volumes, and one that follows none'));
})->with([
    'itself' => ["  app-source:\n    follows: app-source\n"],
    'a volume it does not name' => ["  app-videos:\n    follows: app-source\n"],
    'a volume that follows another' => ["  app-source: {}\n  app-library:\n    follows: app-source\n  app-videos:\n    follows: app-library\n"],
]);

it('creates the secrets and queues the rest of a background install, with the steps it takes', function () {
    $lpod = fakeLpod();
    $manifest = "version: 1\nname: uptime-kuma\ntimers:\n  backup:\n    container: uptime-kuma\n    on_calendar: daily\n";
    $dropIn = ['name' => 'uptime-kuma.container.d/memory.conf', 'content' => "[Container]\nMemory=1G\n"];
    $route = ['role' => 'app', 'host' => 'kuma.home.arpa', 'upstream' => 'systemd-uptime-kuma:3001', 'main' => true, 'via' => null];

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'uptime-kuma',
            'files' => [...$this->files, $dropIn],
            'secrets' => [['name' => 'uptime-kuma-password', 'driver' => 'file', 'value' => 'correct horse battery staple']],
            'source' => ['repository' => 'https://github.com/foxws/quadlets', 'reference' => 'main', 'path' => 'uptime-kuma', 'commit' => 'a41f9c2', 'manifest' => $manifest, 'manifest_path' => ''],
            'routes' => [$route],
            'background' => true,
        ])
        ->assertRedirect()
        ->assertInertiaFlash('task.application', 'uptime-kuma')
        ->assertInertiaFlash('task.status', 'pending');

    $task = ApplicationTask::sole();

    expect($task)
        ->application->toBe('uptime-kuma')
        ->status->toBe(ApplicationTaskStatus::Pending)
        ->user_id->toBe($this->owner->id)
        ->environment_id->toBe($this->environment->id)
        ->and(array_column($task->steps, 'step'))->toBe(['files', 'drop-ins', 'start', 'timers', 'routes']);

    // Validation reads the proxy's routes; the secret is the only write before the job runs.
    expect(collect($lpod->recorded())->pluck('arguments')->reject(fn (array $arguments): bool => $arguments === ['proxy', 'routes', '--json'])->values()->all())
        ->toBe([['secret', 'create', 'uptime-kuma-password', '--driver', 'file', '--stdin', '--json']]);
    Bus::assertDispatched(InstallApplication::class, fn (InstallApplication $job): bool => $job->task->is($task)
        && $job->files === [...$this->files, $dropIn]
        && $job->start
        && $job->source['commit'] === 'a41f9c2'
        && $job->routes === [$route]);
});

it('only lists the steps a background install needs', function () {
    fakeLpod();

    $this->actingAs($this->owner)->post(action([QuadletController::class, 'store'], $this->environment), [
        'application' => 'uptime-kuma',
        'files' => $this->files,
        'start' => false,
        'background' => true,
    ])->assertSessionHasNoErrors();

    expect(array_column(ApplicationTask::sole()->steps, 'step'))->toBe(['files']);
});

it('queues nothing when the secrets of a background install could not be created', function () {
    fakeLpod()->respond('secret create *', new HostResult(1, '', 'a secret named uptime-kuma-password already exists'));

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'uptime-kuma',
            'files' => $this->files,
            'secrets' => [['name' => 'uptime-kuma-password', 'driver' => 'file', 'value' => 'correct horse battery staple']],
            'background' => true,
        ])
        ->assertInertiaFlash('type', 'error')
        ->assertInertiaFlash('title', 'uptime-kuma not installed');

    expect(ApplicationTask::query()->exists())->toBeFalse();
    Bus::assertNotDispatched(InstallApplication::class);
});

it('refuses a background install of an application that is being installed already', function () {
    $lpod = fakeLpod();
    ApplicationTask::factory()->for($this->environment)->create(['status' => ApplicationTaskStatus::Running]);

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'uptime-kuma',
            'files' => $this->files,
            'background' => true,
        ])
        ->assertSessionHasErrors(['application' => 'Pods is installing or removing uptime-kuma already.']);

    $lpod->assertNothingRan();
    Bus::assertNotDispatched(InstallApplication::class);
});

it('installs an application again once its last install finished, or its worker lost it', function (Closure $earlier) {
    fakeLpod();
    $earlier($this->environment);

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'uptime-kuma',
            'files' => $this->files,
            'background' => true,
        ])
        ->assertSessionHasNoErrors();

    Bus::assertDispatched(InstallApplication::class);
})->with([
    'failed' => fn () => fn (Environment $environment) => ApplicationTask::factory()->for($environment)->failed()->create(),
    'lost by its worker' => fn () => fn (Environment $environment) => ApplicationTask::factory()->for($environment)->create([
        'status' => ApplicationTaskStatus::Running,
        'updated_at' => now()->subSeconds(ApplicationTask::StaleAfter + 1),
    ]),
    'of another host' => fn () => fn (Environment $environment) => ApplicationTask::factory()->create(['status' => ApplicationTaskStatus::Running]),
]);

it('does not install edited files in the background', function () {
    fakeLpod();

    $this->actingAs($this->owner)
        ->post(action([QuadletController::class, 'store'], $this->environment), [
            'application' => 'uptime-kuma',
            'files' => $this->files,
            'edit' => true,
            'background' => true,
        ])
        ->assertSessionHasErrors(['background']);

    Bus::assertNotDispatched(InstallApplication::class);
});
