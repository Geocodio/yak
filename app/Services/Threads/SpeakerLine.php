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
     * Text Yak did not write cannot open a Yak line: every opening bracket in front of `Yak:` becomes a parenthesis,
     * wherever it sits in the text and however the lines are broken.
     */
    public static function neutralise(string $text): string
    {
        return preg_replace('/\[(\s*Yak:)/iu', '($1', $text) ?? $text;
    }

    /**
     * `$unverifiedSource` is the source of a message whose sender is only a name another service reported: the line
     * then says where the name comes from and that Yak does not vouch for it.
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
            $sender .= ', a name from ' . self::serviceName($unverifiedSource) . ' that Yak has not verified';
        }

        return "[Yak: {$kind} from {$sender}]\n\n" . self::neutralise($text);
    }

    private static function serviceName(string $source): string
    {
        return match ($source) {
            'slack' => 'Slack',
            'linear' => 'Linear',
            'github_review' => 'GitHub',
            'ci' => 'CI',
            default => 'another service',
        };
    }
}
