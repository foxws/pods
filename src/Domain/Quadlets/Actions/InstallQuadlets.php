<?php

declare(strict_types=1);

namespace Domain\Quadlets\Actions;

use Closure;
use Domain\Applications\Actions\TrackInstallation;
use Domain\Applications\Enums\InstallStep;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\Support\UnitFile;
use Integrations\Lpod\LpodClient;
use SensitiveParameter;

class InstallQuadlets
{
    public function __construct(
        protected LpodClient $lpod,
        protected TrackInstallation $trackInstallation,
    ) {}

    /**
     * Creates the secrets the files need first, so the units find them when they start.
     * Secret values only travel on stdin to lpod; Pods never stores them. Pods does keep
     * the source and a checksum of each file, to tell when they're changed outside Pods.
     *
     * podman quadlet install only takes plain file names, so drop-ins among the files, such as a
     * repository's hello.container.d/memory.conf, are written next to their Quadlets afterwards,
     * with the local ones, and the units start once they're all in place.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @param  list<array{name: string, driver: string, value: string}>  $secrets
     * @param  array{repository: string, reference: string, path: string, commit: ?string, manifest: ?string, manifest_path: ?string}|null  $source
     * @param  bool  $edit  whether these are edited files of the installed application, which keeps its other files
     * @param  list<array{name: string, content: string}>  $dropIns  local drop-ins to write before the units first start, such as a bind volume's folder
     * @param  (Closure(InstallStep): void)|null  $progress  told of each step as it begins, for an install in the background
     */
    public function __invoke(
        Environment $environment,
        string $application,
        array $files,
        array $secrets = [],
        bool $start = true,
        bool $replace = false,
        ?array $source = null,
        bool $edit = false,
        array $dropIns = [],
        ?Closure $progress = null,
    ): void {
        $this->createSecrets($environment, $secrets);

        $writes = [...UnitFile::dropIns($files), ...$dropIns];

        $progress?->__invoke(InstallStep::Files);

        $this->lpod->installQuadlets($environment, $application, UnitFile::withoutDropIns($files), start: $start && $writes === [], replace: $replace);

        if ($writes !== []) {
            $progress?->__invoke(InstallStep::DropIns);
        }

        foreach ($writes as $dropIn) {
            $this->lpod->writeFile($environment, $application, $dropIn['name'], $dropIn['content']);
        }

        if ($start) {
            $progress?->__invoke(InstallStep::Start);
        }

        if ($start && $writes !== []) {
            $this->lpod->up($environment, $application);
        }

        if ($edit) {
            $this->trackInstallation->edited($environment, $application, $files);

            return;
        }

        ($this->trackInstallation)($environment, $application, $files, $source);
    }

    /**
     * Creates the secrets on the host, before the files that need them are installed. An install
     * in the background does this in the request, so the values never go in the queue.
     *
     * @param  list<array{name: string, driver: string, value: string}>  $secrets
     */
    public function createSecrets(Environment $environment, #[SensitiveParameter] array $secrets): void
    {
        foreach ($secrets as $secret) {
            $this->lpod->createSecret($environment, $secret['name'], $secret['driver'], $secret['value']);
        }
    }
}
