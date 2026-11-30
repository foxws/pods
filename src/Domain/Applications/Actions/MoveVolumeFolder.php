<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\Enums\UnitStatus;
use Domain\Applications\Exceptions\CannotMoveVolumeFolderException;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\DataObjects\VolumeFolderData;
use Domain\Volumes\DataObjects\HostVolumeData;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

class MoveVolumeFolder
{
    public function __construct(
        protected LpodClient $lpod,
    ) {}

    /**
     * Points a bind volume, and the paths of its build, at another folder. Podman creates a
     * volume once, so this stops the application, replaces Pods' drop-ins (or removes them to go
     * back to the Quadlet's folder), removes the volume, which never touches the folder itself,
     * and starts the application again when it ran.
     *
     * @throws CannotMoveVolumeFolderException
     * @throws LpodException
     */
    public function __invoke(Environment $environment, string $application, string $volume, string $folder): void
    {
        $files = $this->files($environment, $application);
        $manifest = $environment->installations()->firstWhere('application', $application)?->manifest();
        $chosen = collect(VolumeFolderData::fromFiles($manifest, $files))->firstWhere('volume', $volume);

        if (! $chosen instanceof VolumeFolderData) {
            throw CannotMoveVolumeFolderException::notAsked($application, $volume);
        }

        if ($chosen->overridden_by !== null) {
            throw CannotMoveVolumeFolderException::overridden($volume, $chosen->overridden_by);
        }

        $dropIns = $chosen->dropIns($folder, $files);
        $existing = array_column($files, 'name');
        $removable = array_values(array_intersect(array_diff($chosen->dropInNames(), array_column($dropIns, 'name')), $existing));
        $wasRunning = in_array($this->lpod->application($environment, $application)->application->status, [UnitStatus::Running, UnitStatus::Activating, UnitStatus::Reloading], true);

        $this->lpod->stopAndWait($environment, $application);

        foreach ($dropIns as $dropIn) {
            $this->lpod->writeFile($environment, $application, $dropIn['name'], $dropIn['content']);
        }

        if ($removable !== []) {
            $this->lpod->removeFiles($environment, $application, $removable);
        }

        $podmanVolume = collect($this->lpod->volumes($environment))
            ->first(fn (HostVolumeData $candidate): bool => $candidate->quadlet === "{$volume}.volume");

        if ($podmanVolume instanceof HostVolumeData) {
            $this->lpod->removeVolume($environment, $podmanVolume->name);
        }

        if ($wasRunning) {
            $this->lpod->up($environment, $application);
        }
    }

    /**
     * @return list<array{name: string, content: string}>
     */
    protected function files(Environment $environment, string $application): array
    {
        return array_map(
            fn (QuadletFileData $file): array => ['name' => $file->name, 'content' => $file->content],
            $this->lpod->files($environment, $application),
        );
    }
}
