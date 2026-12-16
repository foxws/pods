<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ApplicationData;
use Domain\Applications\DataObjects\ProxyData;
use Domain\Applications\Enums\UnitStatus;
use Domain\Environments\Models\Environment;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * Whether the Pods proxy is installed and running, from its application's status, and how it takes
 * routes: from the mode Pods saved, or, for a hand-written Caddyfile, from whether that imports
 * sites/*.caddy inside a wildcard site.
 */
class ReadProxy
{
    /**
     * The import of the handlers layout's files, as lpod looked for it.
     */
    public const string HandlersImport = '/^[ \t]*import[ \t]+sites\/\*\.caddy(?:[ \t]|\r?$)/m';

    /**
     * A wildcard site's address on a line of its own, such as "*.example.com {" or "*.example.com, example.com {".
     */
    public const string WildcardSite = '/^[ \t]*\*\.([A-Za-z0-9.-]+)(?:[ \t]*,[^{\n]*)?[ \t]*\{[ \t]*\r?$/m';

    public function __construct(
        protected LpodClient $lpod,
        protected ImportProxySettings $importProxySettings,
    ) {}

    /**
     * @throws LpodException
     */
    public function __invoke(Environment $environment): ProxyData
    {
        $status = $this->status($environment);

        if ($status === null) {
            return new ProxyData;
        }

        [$layout, $domain] = $this->layout($environment);

        return new ProxyData(
            installed: true,
            running: $status === UnitStatus::Running,
            layout: $layout,
            domain: $domain,
        );
    }

    /**
     * The status of the proxy's application, or null when it isn't installed.
     *
     * @throws LpodException
     */
    public function status(Environment $environment): ?UnitStatus
    {
        return array_find(
            $this->lpod->applications($environment),
            fn (ApplicationData $application): bool => $application->name === InstallProxy::Application,
        )?->status;
    }

    /**
     * @return array{string, string|null}
     *
     * @throws LpodException
     */
    protected function layout(Environment $environment): array
    {
        $this->importProxySettings->once($environment);

        $configuration = $environment->proxyConfiguration()->first();

        if ($configuration?->managed) {
            return $configuration->isWildcard()
                ? [RenderProxySite::HandlersLayout, $configuration->domain]
                : [RenderProxySite::SitesLayout, null];
        }

        return self::layoutOf((string) $this->lpod->readMountedFile($environment, InstallProxy::Application, ConfigureProxy::Caddyfile)?->content);
    }

    /**
     * The layout a hand-written Caddyfile takes routes in, and its wildcard site's domain in the handlers layout.
     *
     * @return array{string, string|null}
     */
    public static function layoutOf(string $caddyfile): array
    {
        if (preg_match(self::HandlersImport, $caddyfile) !== 1) {
            return [RenderProxySite::SitesLayout, null];
        }

        $domain = preg_match(self::WildcardSite, $caddyfile, $matches) === 1 ? strtolower($matches[1]) : null;

        return [RenderProxySite::HandlersLayout, $domain];
    }
}
