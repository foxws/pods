<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Whether the Pods proxy is installed and running on a host, and how it takes routes.
 */
#[TypeScript]
class ProxyData extends Data
{
    /**
     * @param  string  $layout  "sites" (a site per hostname) or "handlers" (inside a wildcard site)
     * @param  string|null  $domain  the wildcard site's domain in the handlers layout
     */
    public function __construct(
        public bool $installed = false,
        public bool $running = false,
        public string $layout = 'sites',
        public ?string $domain = null,
    ) {}
}
