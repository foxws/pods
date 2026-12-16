<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ProxySettingsData;
use Domain\Environments\Models\ProxyConfiguration;

/**
 * The proxy's root Caddyfile for its settings, in the shape lpod's "proxy settings set" wrote it for
 * Pods 1.x, so a host's Caddyfile keeps its shape when Pods writes it. Sites in
 * sites/*.Caddyfile work in every mode, and the wildcard mode adds one site for *.DOMAIN with the
 * routes of sites/*.caddy inside it. Caddy's admin API listens on a socket, never a port.
 */
class RenderProxyCaddyfile
{
    /**
     * The first line, which tells a Caddyfile Pods wrote from a hand-written one.
     */
    public const string Header = '# Written by Pods from the proxy settings of this host.';

    public function __invoke(ProxyConfiguration $proxy): string
    {
        $global = array_filter([
            "\tadmin unix//config/admin.sock|0600",
            $proxy->email !== null ? "\temail {$proxy->email}" : null,
            $proxy->mode === 'local' ? "\tlocal_certs" : null,
            $proxy->mode === 'http' ? "\tauto_https off" : null,
            $proxy->isWildcard() ? "\tacme_dns {$proxy->dns_provider} {env.".ProxySettingsData::DnsEnvironment[(string) $proxy->dns_provider].'}' : null,
            // Only behind another proxy do the X-Forwarded-* headers say more than the connection: from a client they're whatever it likes.
            $proxy->mode === 'http' ? "\tservers {\n\t\ttrusted_proxies static private_ranges\n\t}" : null,
        ]);

        $lines = [
            self::Header,
            '# Saving them again replaces this file, so add your own sites in sites/*.Caddyfile.',
            '{',
            ...$global,
            '}',
            '',
            'import sites/*.Caddyfile',
        ];

        if ($proxy->isWildcard()) {
            $lines = [
                ...$lines,
                '',
                "*.{$proxy->domain} {",
                ...($proxy->resolvers !== null ? ["\ttls {", "\t\tresolvers {$proxy->resolvers}", "\t}", ''] : []),
                "\tencode zstd gzip",
                '',
                "\timport sites/*.caddy",
                '',
                "\thandle {",
                "\t\tabort",
                "\t}",
                '}',
            ];
        }

        return implode("\n", $lines)."\n";
    }
}
