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
        $event->setRequest(self::scrubRequest($event->getRequest()));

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

    private const SENSITIVE_NAME = '/secret|code|password|token|key|signature/i';

    /**
     * Drops credential-bearing headers and cookies and masks sensitive query and body fields.
     *
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private static function scrubRequest(array $request): array
    {
        unset($request['cookies']);

        if (isset($request['headers']) && is_array($request['headers'])) {
            $request['headers'] = array_filter(
                $request['headers'],
                fn (string|int $name): bool => ! preg_match('/^(authorization|cookie|proxy-authorization)$|secret|code|password|token|key|signature/i', (string) $name),
                ARRAY_FILTER_USE_KEY,
            );
        }

        if (isset($request['query_string']) && is_string($request['query_string'])) {
            parse_str($request['query_string'], $query);
            $request['query_string'] = http_build_query(self::maskFields($query));
        }

        if (isset($request['data']) && is_array($request['data'])) {
            $request['data'] = self::maskFields($request['data']);
        }

        return SecretRedactor::redactArray($request);
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return array<array-key, mixed>
     */
    private static function maskFields(array $fields): array
    {
        foreach ($fields as $name => $value) {
            if (preg_match(self::SENSITIVE_NAME, (string) $name)) {
                $fields[$name] = SecretRedactor::REPLACEMENT;
            } elseif (is_array($value)) {
                $fields[$name] = self::maskFields($value);
            }
        }

        return $fields;
    }
}
