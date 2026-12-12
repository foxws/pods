<?php

declare(strict_types=1);

namespace Domain\Applications\Enums;

use Foxws\Essentials\Concerns\HasLabels;
use Foxws\Essentials\Contracts\Enumerable;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum InstallStepStatus: string implements Enumerable
{
    use HasLabels;

    case Pending = 'pending';
    case Running = 'running';
    case Done = 'done';
    case Warning = 'warning';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Waiting'),
            self::Running => __('Running'),
            self::Done => __('Done'),
            self::Warning => __('Warning'),
            self::Failed => __('Failed'),
        };
    }
}
