<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ApplicationUpdateData;
use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\Exceptions\CannotUpdateApplicationException;
use Domain\Applications\Models\Installation;
use Domain\Environments\DataObjects\LpodVersionData;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\Actions\InstallQuadlets;
use Domain\Secrets\DataObjects\SecretData;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

class UpdateApplication
{
    public function __construct(
        protected LpodClient $lpod,
        protected InstallQuadlets $installQuadlets,
        protected ApplyManifestTimers $applyManifestTimers,
    ) {}

    /**
     * Installs the files of another tag of the repository an application came from, at the same path,
     * over its files. The new files are checked first, and need no secret the host lacks, so a refused
     * update leaves the application running. Their images are pulled next, while it still runs, so a
     * tag that moved (such as latest) starts on its newest image. Running units only pick up new files
     * when they start, so every unit stops before the install starts them again. That is only when the
     * application ran before the update: a stopped or failed one gets its new files and stays stopped.
     *
     * Files on the host the tag no longer has are removed when asked, before the install starts the
     * units again, but only the ones Pods installed: a drop-in added on the host stays. The files
     * that stay are returned too. The installation remembers what it was updated from, so the
     * application page can ask for the new release's after_update steps. Installing the commit it
     * already has only replaces its files, so what it was last updated from stays.
     *
     * The timers of the new pods.yml replace the old ones. The update is done by then, so a host that
     * refuses them gives the reason instead of failing it.
     *
     * The result says what the update did with the files the tag no longer has, its timers and its units.
     *
     * @throws CannotUpdateApplicationException
     * @throws LpodException
     */
    public function __invoke(Installation $installation, string $tag, bool $removeOldFiles = true): ApplicationUpdateData
    {
        $environment = $installation->environment;
        $application = $installation->application;
        $path = (string) $installation->path;

        if ($installation->repository === null) {
            throw CannotUpdateApplicationException::notFromGit($application);
        }

        $source = $this->lpod->fetchQuadlets($environment, $installation->repository, $tag, $path);
        $files = $source->quadletFiles();

        if ($files === []) {
            throw CannotUpdateApplicationException::noFiles($tag, $path);
        }

        $updatedFrom = match (true) {
            $installation->reference !== $tag => $installation->reference,
            $installation->commit !== null && $installation->commit === $source->commit => $installation->updated_from,
            default => $installation->commit,
        };

        $check = $this->lpod->checkQuadlets($environment, $files);

        if (! $check->valid) {
            throw CannotUpdateApplicationException::invalidFiles($tag, $check->errors, LpodVersionData::fromEnvironment($environment));
        }

        $missingSecrets = $this->missingSecrets($installation, $files);

        if ($missingSecrets !== []) {
            throw CannotUpdateApplicationException::missingSecrets($tag, $missingSecrets);
        }

        $this->pullImages($environment, $tag, $source->images());

        $previousManifest = $installation->manifest();
        $leftOver = array_values(array_diff($this->installedFileNames($installation), array_column($files, 'name')));
        $removable = $removeOldFiles ? array_values(array_intersect($leftOver, array_keys($installation->checksums))) : [];

        $wasRunning = $this->lpod->application($environment, $application)->application->status->isActive();

        $this->lpod->stopAndWait($environment, $application);

        $removed = $removable !== [] ? $this->lpod->removeFiles($environment, $application, $removable) : [];

        ($this->installQuadlets)($environment, $application, $files, start: $wasRunning, replace: true, source: [
            'repository' => $installation->repository,
            'reference' => $tag,
            'path' => $path,
            'commit' => $source->commit,
            'manifest' => $source->manifest_yaml,
            'manifest_path' => $source->manifest_path,
        ]);

        $installation->refresh()->update(['updated_from' => $updatedFrom]);

        $timersError = null;

        try {
            ($this->applyManifestTimers)($environment, $application, $installation->manifest(), $previousManifest);
        } catch (LpodException $exception) {
            $timersError = $exception->getMessage();
        }

        return new ApplicationUpdateData(
            application: $application,
            tag: $tag,
            commit: $installation->commit,
            removed: $removed,
            kept: array_values(array_diff($leftOver, $removed)),
            timers_error: $timersError,
            started: $wasRunning,
            update_steps: $updatedFrom !== null ? ($installation->manifest()->after_update ?? []) : [],
        );
    }

    /**
     * The secrets the files reference with Secret= that the host doesn't have.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @return list<string>
     */
    protected function missingSecrets(Installation $installation, array $files): array
    {
        $referenced = [];

        foreach ($files as $file) {
            preg_match_all('/^Secret=([^,\s]+)/m', $file['content'], $matches);
            array_push($referenced, ...$matches[1]);
        }

        $onHost = array_map(
            fn (SecretData $secret): string => $secret->name,
            array_filter($this->lpod->secrets($installation->environment), fn (SecretData $secret): bool => ! $secret->missing),
        );

        return array_values(array_unique(array_diff($referenced, $onHost)));
    }

    /**
     * Pulls the images of the new files while the application still runs, so the units start on
     * the newest image behind each tag (Quadlet only pulls an image the host lacks), and a failed
     * pull refuses the update before anything stops.
     *
     * @param  list<string>  $images
     *
     * @throws CannotUpdateApplicationException
     */
    protected function pullImages(Environment $environment, string $tag, array $images): void
    {
        foreach ($images as $image) {
            try {
                $this->lpod->pullImage($environment, $image);
            } catch (LpodException $exception) {
                throw CannotUpdateApplicationException::imageNotPulled($tag, $image, $exception);
            }
        }
    }

    /**
     * The application's files on the host, without lpod's own drop-ins and local ones.
     *
     * @return list<string>
     */
    protected function installedFileNames(Installation $installation): array
    {
        return array_values(array_filter(
            array_map(fn (QuadletFileData $file): string => $file->name, $this->lpod->files($installation->environment, $installation->application)),
            SyncInstallation::isTracked(...),
        ));
    }
}
