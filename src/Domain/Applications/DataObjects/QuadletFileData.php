<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\Hidden as HiddenFromTypeScript;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A file of an application on the host, as lpod's APP files lists it. A Quadlet's unit is the
 * service Quadlet generates from it (lpod 4.11.0), with ServiceName= from its drop-ins, such as
 * NAME.service or NAME-pod.service, and its effective directives are its keys as Quadlet and
 * systemd read them, by section and key, with every drop-in merged in (the shared ones, such as
 * container.d, too). Both are null for a drop-in, and for a Quadlet Podman or lpod can't read.
 */
#[TypeScript]
class QuadletFileData extends Data
{
    /**
     * @param  array<string, array<string, list<string>>>|null  $effective  kept on the server: pages don't need it
     */
    public function __construct(
        public string $name,
        public string $path,
        public string $content,
        public ?string $unit = null,
        #[Hidden, HiddenFromTypeScript]
        public ?array $effective = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        return new self(
            name: (string) $payload['name'],
            path: (string) $payload['path'],
            content: (string) $payload['content'],
            unit: isset($payload['unit']) ? (string) $payload['unit'] : null,
            effective: is_array($payload['effective'] ?? null) ? $payload['effective'] : null,
        );
    }

    /**
     * The file as UnitFile and the actions that read keys take it.
     *
     * @return array{name: string, content: string, unit: string|null, effective: array<string, array<string, list<string>>>|null}
     */
    public function forUnitFile(): array
    {
        return ['name' => $this->name, 'content' => $this->content, 'unit' => $this->unit, 'effective' => $this->effective];
    }
}
