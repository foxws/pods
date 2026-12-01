<?php

declare(strict_types=1);

namespace Domain\Environments\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Whether Pods sleeps on the host it runs on, which install.sh --sleep sets up with a socket on Pods'
 * port: after how long without a connection, on which port, and since when.
 */
#[TypeScript]
class PodsSleepData extends Data
{
    /**
     * The drop-in install.sh --sleep writes, with its settings on a "# pods-sleep:" line.
     */
    public const string DropIn = 'pods.container.d/install-sleep.conf';

    public function __construct(
        public bool $sleeps,
        public ?string $after,
        public ?int $port,
        public ?string $since,
        public bool $routed,
    ) {}

    /**
     * @param  string|null  $dropIn  the content of the sleep drop-in, or null when Pods has none
     * @param  bool  $routed  whether Pods has a route through the proxy, which can't wake it
     */
    public static function fromDropIn(?string $dropIn, bool $routed): self
    {
        $settings = self::settingsOf($dropIn ?? '');

        return new self(
            sleeps: $dropIn !== null,
            after: $settings['after'] ?? null,
            port: isset($settings['port']) && ctype_digit($settings['port']) ? (int) $settings['port'] : null,
            since: $settings['since'] ?? null,
            routed: $routed,
        );
    }

    /**
     * @return array<string, string>
     */
    protected static function settingsOf(string $dropIn): array
    {
        if (! preg_match('/^# pods-sleep:(.*)$/m', $dropIn, $line)) {
            return [];
        }

        preg_match_all('/(\w+)=(\S+)/', $line[1], $pairs, PREG_SET_ORDER);

        return collect($pairs)
            ->mapWithKeys(fn (array $pair): array => [$pair[1] => $pair[2]])
            ->all();
    }
}
