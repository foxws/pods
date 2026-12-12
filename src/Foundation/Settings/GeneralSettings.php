<?php

declare(strict_types=1);

namespace Foundation\Settings;

use Domain\Shared\Enums\Locale;
use Spatie\LaravelSettings\Settings;

class GeneralSettings extends Settings
{
    public string $site_name = 'Laravel';

    public string $timezone = 'UTC';

    public Locale $default_locale = Locale::EnUs;

    public bool $allow_registration = false;

    /**
     * Seconds between reloads of an idle host page, for what changed outside Pods (0 turns them off).
     * Pods' own changes reach open pages at once, and a page reloads every 5 seconds (or sooner, when this is shorter)
     * while a unit changes state. The choices are the cases of HostRefresh.
     */
    public int $host_refresh = 10;

    /**
     * What Pods writes to its log, which production sends to the journal. The choices are the cases of Logging.
     */
    public string $logging = 'problems';

    public static function group(): string
    {
        return 'general';
    }
}
