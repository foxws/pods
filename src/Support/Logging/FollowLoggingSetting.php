<?php

declare(strict_types=1);

namespace Support\Logging;

use Illuminate\Log\Logger;

/**
 * Lets a log channel write only what Settings, General, Logging asks for (a channel's `tap`).
 */
class FollowLoggingSetting
{
    public function __invoke(Logger $logger): void
    {
        /** @var \Monolog\Logger $monolog */
        $monolog = $logger->getLogger();

        $monolog->setHandlers(array_map(
            fn ($handler): LoggingSettingHandler => new LoggingSettingHandler($handler),
            $monolog->getHandlers(),
        ));
    }
}
