<?php

declare(strict_types=1);

namespace Domain\Applications\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * How long an application is quiet before suspend pauses its background containers, as lpod's
 * suspend reads it (ParseDuration): up to four parts separated by spaces, such as 15min or
 * 1h 30min, from one minute, the step of its timer, to 30 days. It takes no part without a unit,
 * nor parts written together (1h30min), which a systemd time span would.
 */
class IsSuspendTimeSpan implements ValidationRule
{
    public const int MinimumSeconds = 60;

    public const int MaximumSeconds = 30 * 24 * 60 * 60;

    protected const string PartPattern = '/^(\d+)(s|sec|second|seconds|m|min|minute|minutes|h|hr|hour|hours|d|day|days)$/';

    protected const array SecondsPerUnit = [
        's' => 1, 'sec' => 1, 'second' => 1, 'seconds' => 1,
        'm' => 60, 'min' => 60, 'minute' => 60, 'minutes' => 60,
        'h' => 3600, 'hr' => 3600, 'hour' => 3600, 'hours' => 3600,
        'd' => 86400, 'day' => 86400, 'days' => 86400,
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $seconds = is_string($value) ? self::seconds($value) : null;

        if ($seconds !== null && $seconds >= self::MinimumSeconds && $seconds <= self::MaximumSeconds) {
            return;
        }

        $fail(__(':attribute is a time span from 1min to 30d, such as 15min or 1h 30min.'));
    }

    /**
     * The time span in seconds, or null when it isn't one.
     */
    public static function seconds(string $timeSpan): ?int
    {
        $parts = preg_split('/\s+/', trim($timeSpan), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($parts === [] || count($parts) > 4) {
            return null;
        }

        $seconds = 0;

        foreach ($parts as $part) {
            if (preg_match(self::PartPattern, $part, $matches) !== 1 || (int) $matches[1] > 1000000) {
                return null;
            }

            $seconds += (int) $matches[1] * self::SecondsPerUnit[$matches[2]];
        }

        return $seconds;
    }
}
