<?php

declare(strict_types=1);

namespace Domain\Containers\DataObjects;

use Domain\Shared\Concerns\ReadsLpodPayloads;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What a command run in a container printed, and its exit code. lpod keeps the last 64 KiB of each output.
 */
#[TypeScript]
class ContainerExecResultData extends Data
{
    use ReadsLpodPayloads;

    public function __construct(
        public int $exit_code = 1,
        public string $stdout = '',
        public string $stderr = '',
    ) {}

    public function successful(): bool
    {
        return $this->exit_code === 0;
    }

    /**
     * What the command printed on stdout, without the colors and other terminal escape sequences that a page
     * would show as text, such as Artisan's.
     */
    public function plainStdout(): string
    {
        return self::withoutEscapes($this->stdout);
    }

    /**
     * What the command printed on stderr, without terminal escape sequences (see plainStdout()).
     */
    public function plainStderr(): string
    {
        return self::withoutEscapes($this->stderr);
    }

    /**
     * Removes CSI sequences (colors, cursor movement) and OSC sequences (titles, links).
     */
    protected static function withoutEscapes(string $output): string
    {
        return (string) preg_replace('/\e\[[0-?]*[ -\/]*[@-~]|\e\][^\a\e]*(?:\a|\e\\\\)/', '', $output);
    }
}
