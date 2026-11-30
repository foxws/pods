<?php

declare(strict_types=1);

namespace Domain\Applications\Enums;

use Illuminate\Support\Facades\File;

/**
 * The shell scripts Pods runs inside the proxy's container with "container exec -- sh -c", kept as
 * files in resources/scripts/proxy so they can be read and checked as shell, not as PHP strings.
 * They're POSIX sh, for the Caddy image's BusyBox.
 */
enum ProxyScript: string
{
    /**
     * Replaces the root Caddyfile with the one on stdin, once caddy validate accepts it.
     */
    case WriteCaddyfile = 'write-caddyfile';

    /**
     * Writes or removes one application's site file.
     */
    case WriteSite = 'write-site';

    public function path(): string
    {
        return resource_path("scripts/proxy/{$this->value}.sh");
    }

    /**
     * The script. It's read when it runs, only on a save, so no cache is worth the Octane state.
     */
    public function contents(): string
    {
        return File::get($this->path());
    }
}
