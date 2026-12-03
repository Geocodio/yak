<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Logger as MonologLogger;
use Sentry\Laravel\SentryHandler;
use Sentry\State\HubInterface;

/**
 * Forwards log lines to Sentry. Does nothing observable while no DSN is configured.
 *
 * Usage in a channel's `tap`: `SentryLogTap::class . ':yak'` or `':default'`.
 * The yak channel sends warnings too (when sentry.yak_log_warnings is on) and reports logged exceptions.
 * Other channels send errors and above, and skip records that carry an exception because the exception handler already reports those.
 */
class SentryLogTap
{
    public function __invoke(Logger $logger, string $channel = 'default'): void
    {
        $monolog = $logger->getLogger();

        if (! $monolog instanceof MonologLogger) {
            return;
        }

        $isYakChannel = $channel === 'yak';
        $level = $isYakChannel && config('sentry.yak_log_warnings') ? 'warning' : 'error';

        $monolog->pushHandler(new SentryHandler(
            app(HubInterface::class),
            MonologLogger::toMonologLevel($level)->value,
            true,
            $isYakChannel,
        ));
    }
}
