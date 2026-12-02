<?php

namespace App\Logging;

use App\Support\SecretRedactor;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;

/**
 * Scrubs every free-text part of an outgoing Sentry event with the same redactor the log files use.
 */
class SentryBeforeSend
{
    public static function handle(Event $event, ?EventHint $hint = null): Event
    {
        $event->setMessage(SecretRedactor::redact((string) $event->getMessage()));
        $event->setLogger($event->getLogger() === null ? null : SecretRedactor::redact($event->getLogger()));

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(SecretRedactor::redact($exception->getValue()));

            foreach ($exception->getStacktrace()?->getFrames() ?? [] as $frame) {
                $frame->setVars(SecretRedactor::redactArray($frame->getVars()));
                $frame->setPreContext(SecretRedactor::redactArray($frame->getPreContext()));
                $frame->setPostContext(SecretRedactor::redactArray($frame->getPostContext()));
                $frame->setContextLine($frame->getContextLine() === null ? null : SecretRedactor::redact($frame->getContextLine()));
            }
        }

        $event->setExtra(SecretRedactor::redactArray($event->getExtra()));
        $event->setTags(SecretRedactor::redactArray($event->getTags()));
        $event->setRequest(SecretRedactor::redactArray($event->getRequest()));

        $contexts = SecretRedactor::redactArray($event->getContexts());
        foreach ($contexts as $name => $context) {
            $event->setContext((string) $name, $context);
        }

        $event->setBreadcrumb(array_map(
            fn (Breadcrumb $breadcrumb): Breadcrumb => new Breadcrumb(
                $breadcrumb->getLevel(),
                $breadcrumb->getType(),
                $breadcrumb->getCategory(),
                $breadcrumb->getMessage() === null ? null : SecretRedactor::redact($breadcrumb->getMessage()),
                SecretRedactor::redactArray($breadcrumb->getMetadata()),
                $breadcrumb->getTimestamp(),
            ),
            $event->getBreadcrumbs(),
        ));

        return $event;
    }
}
