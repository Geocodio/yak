<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Handler\ProcessableHandlerInterface;
use Monolog\Logger as MonologLogger;

/**
 * Redacts what the channel's own handlers write. The processor sits on each handler, not on the logger,
 * so the Sentry handler of SentryLogTap still receives the exception object and not its text.
 * List this tap before SentryLogTap.
 */
class RedactSecretsTap
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if (! $monolog instanceof MonologLogger) {
            return;
        }

        foreach ($monolog->getHandlers() as $handler) {
            if ($handler instanceof ProcessableHandlerInterface) {
                $handler->pushProcessor(new RedactSecrets);
            }
        }
    }
}
