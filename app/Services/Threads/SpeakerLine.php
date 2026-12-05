<?php

namespace App\Services\Threads;

use Normalizer;

/**
 * The one line Yak writes in front of a person's message so Claude knows who is speaking. Yak is the only author
 * of a line that starts with `[Yak:`: the name and the text are cleaned so nothing a person types can produce a second one.
 */
final class SpeakerLine
{
    public const string UNKNOWN_SENDER = 'someone without a Yak account';

    /** Fillers that render as nothing although they are letters. */
    private const string FILLERS = '\x{115F}\x{1160}\x{3164}\x{FFA0}';

    /** A character that counts toward the spelling: a letter, digit, symbol (circled letters), or colon. Fillers do not count. */
    private const string SIGNIFICANT_CHARACTERS = '\p{L}\p{N}\p{So}:\x{FF1A}';

    private const string SIGNIFICANT = '(?![' . self::FILLERS . '])[' . self::SIGNIFICANT_CHARACTERS . ']';

    /** Everything else: spaces, format characters, combining marks, punctuation and fillers. */
    private const string SKIPPABLE = '(?:' . self::ASCII_SKIPPABLE . '|[^' . self::SIGNIFICANT_CHARACTERS . ']|[' . self::FILLERS . '])';

    /** The ASCII characters that are not letters, digits or a colon, listed first so they match without a property lookup. */
    private const string ASCII_SKIPPABLE = '[\x00-\x2F\x3B-\x40\x5B-\x60\x7B-\x7F]';

    /** How many significant characters after a bracket are read, and how many skippable ones may precede each. */
    private const int SIGNIFICANT_READ = 8;

    private const int SKIPPABLE_PER_CHARACTER = 40;

    /**
     * Text Yak did not write cannot open a Yak line. Every opening bracket (`[` and any other Unicode open
     * punctuation, such as full-width, CJK and curly brackets) is checked by what the characters after it spell: up
     * to eight letters, digits, symbols or colons are read, each preceded by up to forty skippable characters
     * (spaces, punctuation, format characters, combining marks, fillers). The characters are decomposed with
     * ext-intl when it is present, lower-cased and reduced to letters, digits and colons; when that spells `yak:`,
     * the bracket becomes `(`. Every quantifier is bounded and possessive, so the cost is linear. Text that is not
     * valid UTF-8 is scrubbed first, and if the pattern fails every opening bracket is replaced, so text is never
     * returned uncleaned. Two limits: letters from other alphabets that only look like Y, a or k are not folded, and
     * more than forty skippable characters between the bracket and the word, or between its letters, are not caught.
     */
    public static function neutralise(string $text): string
    {
        $scrubbed = mb_scrub($text, 'UTF-8');
        $read = '(?:' . self::SKIPPABLE . '{0,' . self::SKIPPABLE_PER_CHARACTER . '}+' . self::SIGNIFICANT . '){1,' . self::SIGNIFICANT_READ . '}+';
        $cleaned = preg_replace_callback(
            '/\p{Ps}(?=(' . $read . '))/su',
            fn (array $match): string => self::spellsYak($match[1]) ? '(' : mb_substr($match[0], 0, 1),
            $scrubbed,
        );

        return $cleaned ?? self::replaceEveryOpeningBracket($scrubbed);
    }

    private static function spellsYak(string $read): bool
    {
        // Without a colon in an ASCII read nothing can spell `yak:`; this keeps long runs of brackets cheap.
        if (! str_contains($read, ':') && ! preg_match('/[^\x00-\x7F]/', $read)) {
            return false;
        }

        return str_starts_with(self::spelling($read), 'yak:');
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

        return preg_replace('/[^\p{L}\p{N}:]|[' . self::FILLERS . ']/u', '', $window) ?? 'yak:';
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
