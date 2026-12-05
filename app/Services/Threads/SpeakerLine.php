<?php

namespace App\Services\Threads;

/**
 * The one line Yak writes in front of a person's message so Claude knows who is speaking. Yak is the only author
 * of a line that starts with `[Yak:`: the name and the text are cleaned so nothing a person types can produce a second one.
 */
final class SpeakerLine
{
    public const string UNKNOWN_SENDER = 'someone without a Yak account';

    /**
     * @param  'request'|'steer'  $kind
     */
    public static function wrap(string $kind, ?string $name, string $text): string
    {
        $cleanName = trim(str_replace(["\r", "\n", '[', ']'], '', (string) $name));
        $cleanText = preg_replace('/^([ \t]*)\[Yak:/m', ' $1[Yak:', $text) ?? $text;

        return "[Yak: {$kind} from " . ($cleanName === '' ? self::UNKNOWN_SENDER : $cleanName) . "]\n\n" . $cleanText;
    }
}
