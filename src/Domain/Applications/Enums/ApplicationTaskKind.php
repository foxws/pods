<?php

declare(strict_types=1);

namespace Domain\Applications\Enums;

use Foxws\Essentials\Concerns\HasLabels;
use Foxws\Essentials\Contracts\Enumerable;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum ApplicationTaskKind: string implements Enumerable
{
    use HasLabels;

    case Install = 'install';
    case Remove = 'remove';

    public function label(): string
    {
        return match ($this) {
            self::Install => __('Install'),
            self::Remove => __('Remove'),
        };
    }
}
