<?php

declare(strict_types=1);

namespace Domain\Containers\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What a command run in a container printed, and its exit code. lpod keeps the last 64 KiB of each output.
 */
#[TypeScript]
class ContainerExecResultData extends Data
{
    public function __construct(
        public int $exit_code,
        public string $stdout,
        public string $stderr,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        return new self(
            exit_code: (int) ($payload['exit_code'] ?? 1),
            stdout: (string) ($payload['stdout'] ?? ''),
            stderr: (string) ($payload['stderr'] ?? ''),
        );
    }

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
