<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\Exceptions\CannotSuspendApplicationException;
use Domain\Environments\Models\Environment;
use Foundation\Settings\ProxySettings;

/**
 * The file on the host that the proxy writes a line to for each visit to an application, which lpod's
 * suspend watches: HOME/VISITS_DIRECTORY/APP.log. The home directory is the host user's, which lpod
 * reports in "version --json" and Pods keeps in the host's facts. Without it, there's no file:
 * lpod needs an absolute path, and a guessed one would never wake anything.
 */
class ResolveVisitsFile
{
    public function __construct(
        protected ProxySettings $settings,
    ) {}

    public function __invoke(Environment $environment, string $application): ?string
    {
        $home = $environment->facts['home'] ?? null;

        if (! is_string($home) || ! str_starts_with($home, '/') || preg_match('/[%\r\n\x00]/', $home) === 1) {
            return null;
        }

        $segments = array_filter(
            explode('/', "{$home}/{$this->settings->visits_directory}"),
            fn (string $segment): bool => ! in_array($segment, ['', '.', '..'], true),
        );

        return '/'.implode('/', [...$segments, "{$application}.log"]);
    }

    /**
     * @throws CannotSuspendApplicationException
     */
    public function orFail(Environment $environment, string $application): string
    {
        return $this($environment, $application) ?? throw CannotSuspendApplicationException::homeUnknown();
    }
}
