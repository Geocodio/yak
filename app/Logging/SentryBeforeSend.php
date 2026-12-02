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
        }

        $event->setExtra(SecretRedactor::redactArray($event->getExtra()));
        $event->setTags(SecretRedactor::redactArray($event->getTags()));
        $event->setRequest(SecretRedactor::redactArray($event->getRequest()));

        $contexts = SecretRedactor::redactArray($event->getContexts());
        foreach ($contexts as $name => $context) {
            $event->setContext((string) $name, $context);
        }

        $event->setBreadcrumb(array_map(
            fn (Breadcrumb $breadcrumb): Breadcrumb => $breadcrumb
                ->withMessage(SecretRedactor::redact((string) $breadcrumb->getMessage()))
                ->withMetadata(SecretRedactor::redactArray($breadcrumb->getMetadata())),
            $event->getBreadcrumbs(),
        ));

        return $event;
    }
}
