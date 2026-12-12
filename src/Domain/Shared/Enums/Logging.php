<?php

declare(strict_types=1);

namespace Domain\Shared\Enums;

use Foundation\Settings\GeneralSettings;
use Foxws\Essentials\Concerns\HasLabels;
use Foxws\Essentials\Contracts\Enumerable;
use Monolog\Level;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What Pods writes to its log, which production sends to the journal, as GeneralSettings::$logging keeps it.
 */
#[TypeScript]
enum Logging: string implements Enumerable
{
    use HasLabels;

    /** Errors in Pods itself, such as a failed job or a bug. Pages and toasts show what failed on a host. */
    case Errors = 'errors';

    /** Also warnings, and a line for each host error, at most once every 10 minutes per message. */
    case Problems = 'problems';

    /** Every entry, mails sent through the log mailer among them, and every host error with its stack trace. */
    case Everything = 'everything';

    /**
     * The setting, or Problems when it can't be read (no database yet), since this runs while Pods logs an error.
     */
    public static function current(): self
    {
        return rescue(
            fn (): self => self::tryFrom(app(GeneralSettings::class)->logging) ?? self::Problems,
            self::Problems,
            report: false,
        );
    }

    /**
     * The lowest level Pods writes.
     */
    public function level(): Level
    {
        return match ($this) {
            self::Errors => Level::Error,
            self::Problems => Level::Warning,
            self::Everything => Level::Debug,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Errors => __('Errors in Pods'),
            self::Problems => __('Errors and host problems'),
            self::Everything => __('Everything'),
        };
    }
}
