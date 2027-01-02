<?php

namespace App\Logging;

use App\Support\SecretRedactor;
use BackedEnum;
use DateTimeInterface;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Throwable;
use WeakMap;

/**
 * Scrubs every free-text part of an outgoing Sentry event with the same redactor the log files use,
 * and cuts each part: the SDK sends messages and log context at full length, and encoding a huge event runs out of memory.
 * Drops an exception that was already sent: Laravel reports a crash and also logs it, and both paths lead here.
 */
class SentryBeforeSend
{
    /** The most bytes one message, log context, breadcrumb or stack frame may add to an event. */
    private const MAX_PART_BYTES = 16_384;

    private const CUT = '[cut]';

    /** @var WeakMap<Throwable, true>|null */
    private static ?WeakMap $sentExceptions = null;

    public static function handle(Event $event, ?EventHint $hint = null): ?Event
    {
        if ($hint?->exception !== null) {
            self::$sentExceptions ??= new WeakMap;

            if (isset(self::$sentExceptions[$hint->exception])) {
                return null;
            }

            self::$sentExceptions[$hint->exception] = true;
        }

        $event->setMessage(self::scrubText((string) $event->getMessage()));
        $event->setLogger($event->getLogger() === null ? null : SecretRedactor::redact($event->getLogger()));

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(self::scrubText($exception->getValue()));

            foreach ($exception->getStacktrace()?->getFrames() ?? [] as $frame) {
                $frame->setVars(self::scrubData($frame->getVars()));
                $frame->setPreContext(SecretRedactor::redactArray($frame->getPreContext()));
                $frame->setPostContext(SecretRedactor::redactArray($frame->getPostContext()));
                $frame->setContextLine($frame->getContextLine() === null ? null : SecretRedactor::redact($frame->getContextLine()));
            }
        }

        $event->setExtra(self::scrubData($event->getExtra()));
        $event->setTags(SecretRedactor::redactArray($event->getTags()));
        $event->setRequest(self::scrubRequest($event->getRequest()));

        foreach ($event->getContexts() as $name => $context) {
            $event->setContext((string) $name, self::scrubData($context));
        }

        $event->setBreadcrumb(array_map(
            fn (Breadcrumb $breadcrumb): Breadcrumb => new Breadcrumb(
                $breadcrumb->getLevel(),
                $breadcrumb->getType(),
                $breadcrumb->getCategory(),
                $breadcrumb->getMessage() === null ? null : self::scrubText($breadcrumb->getMessage()),
                self::scrubData($breadcrumb->getMetadata()),
                $breadcrumb->getTimestamp(),
            ),
            $event->getBreadcrumbs(),
        ));

        return $event;
    }

    private const SENSITIVE_NAME = '/secret|code|password|token|key|signature/i';

    private static function scrubText(string $text, int $maxBytes = self::MAX_PART_BYTES): string
    {
        // Redact before the cut: a token cut in half no longer matches its pattern.
        $text = SecretRedactor::redact($text);

        return strlen($text) > $maxBytes ? substr($text, 0, $maxBytes) . self::CUT : $text;
    }

    /**
     * Redacts the data and leaves out what does not fit in the bytes left. Names an object by its class:
     * its public properties would otherwise be sent whole and without redaction.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function scrubData(array $data, int &$bytesLeft = self::MAX_PART_BYTES): array
    {
        $scrubbed = [];

        foreach ($data as $key => $value) {
            if ($bytesLeft <= 0) {
                $scrubbed[self::CUT] = self::CUT;

                break;
            }

            // Counts a few bytes for the quotes and separators, so empty values use up the limit too.
            $bytesLeft -= strlen((string) $key) + 8;

            if (is_object($value) && ! $value instanceof DateTimeInterface && ! $value instanceof BackedEnum) {
                $value = $value::class;
            }

            if (is_string($value)) {
                $value = self::scrubText($value, max(0, $bytesLeft));
                $bytesLeft -= strlen($value);
            } elseif (is_array($value)) {
                $value = self::scrubData($value, $bytesLeft);
            }

            $scrubbed[$key] = $value;
        }

        return $scrubbed;
    }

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
