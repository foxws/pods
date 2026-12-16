<?php

declare(strict_types=1);

namespace Domain\Quadlets\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The result of running Quadlet files through podman quadlet --dryrun, and what they reach on the
 * host beyond their containers (lpod 4.7.0; empty from an older lpod).
 */
#[TypeScript]
class QuadletCheckData extends Data
{
    use ReadsLpodPayloads;

    /**
     * @param  list<string>  $errors
     * @param  list<string>  $units
     * @param  list<QuadletHostAccessData>  $host_access
     */
    public function __construct(
        public bool $valid = false,
        public array $errors = [],
        public array $units = [],
        public array $host_access = [],
    ) {}
}
