<?php

namespace App\Services\Threads;

/**
 * The one line Yak writes in front of a person's message so Claude knows who is speaking. Yak is the only author
 * of a line that starts with `[Yak:`: the name and the text are cleaned so nothing a person types can produce a second one.
 */
final class SpeakerLine
{
    public const string UNKNOWN_SENDER = 'someone without a Yak account';

    /** Opening brackets that can start a look-alike of the wrapper: ASCII, full-width, lenticular, tortoise shell, white square. */
    private const string OPENING_BRACKET = '[\[\x{FF3B}\x{3010}\x{3014}\x{27E6}]';

    /** Characters that are invisible or blank between the bracket and the word, or around its colon. */
    private const string BLANK = '[\s\p{Cf}]*';

    private const string INVISIBLE = '\p{Cf}*';

    private const string COLON = '[:\x{FF1A}]';

    /**
     * Text Yak did not write cannot open a Yak line: an opening bracket in front of `Yak:` becomes a parenthesis,
     * wherever it sits in the text and however the lines are broken. It covers any case, invisible format characters
     * inside the sequence, and the full-width and common East Asian forms of the bracket and the colon. It does not
     * cover homoglyph letters from other alphabets. Text that is not valid UTF-8 is scrubbed first, and a failed
     * pattern falls back to a byte-wise replace, so text is never returned uncleaned.
     */
    public static function neutralise(string $text): string
    {
        $word = self::INVISIBLE . 'Y' . self::INVISIBLE . 'a' . self::INVISIBLE . 'k' . self::BLANK . self::COLON;
        $scrubbed = mb_scrub($text, 'UTF-8');

        return preg_replace('/' . self::OPENING_BRACKET . '(?=' . self::BLANK . $word . ')/iu', '(', $scrubbed)
            ?? preg_replace('/\[(?=\s*Yak:)/i', '(', $text)
            ?? str_replace('[', '(', $text);
    }

    /**
     * `$unverifiedSource` is the source of a message with no Yak user behind it: the line then says where the name
     * comes from (when the source is a service) and that Yak does not vouch for it. `thread` or an empty string says
     * it is unverified without naming a service.
     *
     * @param  'request'|'steer'  $kind
     */
    public static function wrap(string $kind, ?string $name, string $text, ?string $unverifiedSource = null): string
    {
        $cleanName = str_replace(["\r", "\n", '[', ']'], '', (string) $name);

        if ($unverifiedSource !== null) {
            $cleanName = str_replace(',', '', $cleanName);
        }

        $cleanName = trim($cleanName);
        $sender = $cleanName === '' ? self::UNKNOWN_SENDER : $cleanName;

        if ($cleanName !== '' && $unverifiedSource !== null) {
            $service = self::serviceName($unverifiedSource);
            $sender .= ($service === null ? ', a name' : ", a name from {$service}") . ' that Yak has not verified';
        }

        return "[Yak: {$kind} from {$sender}]\n\n" . self::neutralise($text);
    }

    private static function serviceName(string $source): ?string
    {
        return match ($source) {
            'thread', '' => null,
            'slack' => 'Slack',
            'linear' => 'Linear',
            'github_review' => 'GitHub',
            'ci' => 'CI',
            default => 'another service',
        };
    }
}
