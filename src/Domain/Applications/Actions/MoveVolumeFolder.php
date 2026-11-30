<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\Enums\UnitStatus;
use Domain\Applications\Exceptions\CannotMoveVolumeFolderException;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\DataObjects\VolumeFolderData;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

class MoveVolumeFolder
{
    public function __construct(
        protected LpodClient $lpod,
    ) {}

    /**
     * Points a bind volume, the paths of its build and the volumes that follow it from inside
     * its folder at another folder. Podman creates a volume once, so this stops the application,
     * replaces Pods' drop-ins (or removes them to go back to the Quadlet's folder), removes the
     * volumes, which never touches the folders themselves, and starts the application again
     * when it ran.
     *
     * @throws CannotMoveVolumeFolderException
     * @throws LpodException
     */
    public function __invoke(Environment $environment, string $application, string $volume, string $folder): void
    {
        $files = $this->files($environment, $application);
        $manifest = $environment->installations()->firstWhere('application', $application)?->manifest();
        $asked = VolumeFolderData::fromFiles($manifest, $files);
        $folders = collect($asked)->keyBy('volume');

        if (! $folders->has($volume)) {
            throw CannotMoveVolumeFolderException::notAsked($application, $volume);
        }

        $moves = VolumeFolderData::withFollowers($asked, [$volume => $folder]);
        $dropIns = [];
        $removable = [];

        foreach ($moves as $moved => $to) {
            /** @var VolumeFolderData $chosen */
            $chosen = $folders->get($moved);

            if ($chosen->overridden_by !== null) {
                throw CannotMoveVolumeFolderException::overridden($moved, $chosen->overridden_by);
            }

            $written = $chosen->dropIns($to, $files);
            $dropIns = [...$dropIns, ...$written];
            $removable = [...$removable, ...array_diff($chosen->dropInNames(), array_column($written, 'name'))];
        }

        $removable = array_values(array_intersect($removable, array_column($files, 'name')));
        $wasRunning = in_array($this->lpod->application($environment, $application)->application->status, [UnitStatus::Running, UnitStatus::Activating, UnitStatus::Reloading], true);

        $this->lpod->stopAndWait($environment, $application);

        foreach ($dropIns as $dropIn) {
            $this->lpod->writeFile($environment, $application, $dropIn['name'], $dropIn['content']);
        }

        if ($removable !== []) {
            $this->lpod->removeFiles($environment, $application, $removable);
        }

        $quadlets = array_map(fn (string $moved): string => "{$moved}.volume", array_keys($moves));

        foreach ($this->lpod->volumes($environment) as $podmanVolume) {
            if (in_array($podmanVolume->quadlet, $quadlets, true)) {
                $this->lpod->removeVolume($environment, $podmanVolume->name);
            }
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
