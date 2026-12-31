<?php

namespace App\Logging;

use App\Support\SecretRedactor;
use Illuminate\Log\Logger;
use Monolog\Logger as MonologLogger;
use Monolog\LogRecord;
use Sentry\Laravel\SentryHandler;
use Sentry\State\HubInterface;

/**
 * Forwards log lines to Sentry. Does nothing observable while no DSN is configured.
 *
 * Usage in a channel's `tap`: `SentryLogTap::class . ':yak'` or `':default'`.
 * The yak channel sends warnings too (when sentry.yak_log_warnings is on). Other channels send errors and above.
 * A logged exception is sent as an exception. SentryBeforeSend drops it when the exception handler already reported it.
 */
class SentryLogTap
{
    public function __invoke(Logger $logger, string $channel = 'default'): void
    {
        $monolog = $logger->getLogger();

        if (! $monolog instanceof MonologLogger) {
            return;
        }

        $level = $channel === 'yak' && config('sentry.yak_log_warnings') ? 'warning' : 'error';

        $handler = new SentryHandler(app(HubInterface::class), MonologLogger::toMonologLevel($level)->value);

        // Covers the context that becomes the user and the fingerprint of the event, which SentryBeforeSend does not redact.
        $handler->pushProcessor(fn (LogRecord $record): LogRecord => $record->with(context: SecretRedactor::redactArray($record->context)));

        $monolog->pushHandler($handler);
    }
}
