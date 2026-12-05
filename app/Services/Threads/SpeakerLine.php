<?php

namespace App\Services\Threads;

/**
 * The one line Yak writes in front of a person's message so Claude knows who is speaking. Yak is the only author
 * of a line that starts with `[Yak:`: the name and the text are cleaned so nothing a person types can produce a second one.
 */
final class SpeakerLine
{
    public const string UNKNOWN_SENDER = 'someone without a Yak account';

    /** How many characters after an opening bracket are read to decide what they spell. */
    private const int WINDOW = 24;

    /**
     * Text Yak did not write cannot open a Yak line. Every opening bracket (`[` and any other Unicode open
     * punctuation, such as full-width, CJK and curly brackets) is checked by what the next 24 characters spell once
     * everything that is not a letter, digit or colon is ignored (spaces, punctuation, combining marks, format
     * characters and fillers all drop out; compatibility forms are folded when ext-intl is present). When the
     * spelling starts with `yak:`, that bracket becomes `(`. The window is bounded, so the cost is linear. Text that
     * is not valid UTF-8 is scrubbed first, and if the pattern fails every opening bracket is replaced, so text is
     * never returned uncleaned. Letters from other alphabets that look like Y, a or k are not folded.
     */
    public static function neutralise(string $text): string
    {
        $scrubbed = mb_scrub($text, 'UTF-8');
        $cleaned = preg_replace_callback(
            '/\p{Ps}(?=(.{0,' . self::WINDOW . '}))/su',
            fn (array $match): string => self::spellsYak($match[1]) ? '(' : mb_substr($match[0], 0, 1),
            $scrubbed,
        );

        return $cleaned ?? self::replaceEveryOpeningBracket($scrubbed);
    }

    private static function spellsYak(string $window): bool
    {
        // A window with only ASCII and no colon cannot spell `yak:`; this keeps long runs of brackets cheap.
        if (! str_contains($window, ':') && ! preg_match('/[^\x00-\x7F]/', $window)) {
            return false;
        }

        return str_starts_with(self::spelling($window), 'yak:');
    }

    /**
     * The letters, digits and colons of the text, lower case. Compatibility forms are folded to their plain letters
     * when ext-intl is present, and fillers that render as nothing are dropped.
     */
    private static function spelling(string $window): string
    {
        if (class_exists(Normalizer::class)) {
            $window = Normalizer::normalize($window, Normalizer::FORM_KD) ?: $window;
        }

        $window = str_replace("\u{FF1A}", ':', mb_strtolower($window));

        return preg_replace('/[^\p{L}\p{N}:]|[\x{115F}\x{1160}\x{3164}\x{FFA0}]/u', '', $window) ?? 'yak:';
    }

    private static function replaceEveryOpeningBracket(string $text): string
    {
        $characters = array_map(fn (string $character): string => $character === '[' || preg_match('/^\p{Ps}$/u', $character) === 1 ? '(' : $character, mb_str_split($text));

        return implode('', $characters);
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
