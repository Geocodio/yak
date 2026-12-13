<?php

namespace App\Support;

/**
 * Reads the stored text of an email request (the note, a rule, then the forwarded mail with its
 * own header) and turns plain text into HTML that keeps what the sender typed: line breaks and
 * bullet lists. Nothing from the mail is ever passed on as markup.
 */
final class EmailBody
{
    private const string SEPARATOR = "\n\n---\n\n";

    private const string BULLET = '/^\s*(?:[•·▪◦*-]|–)\s+(.*)$/u';

    /**
     * @return array{note: string, forwarded: ?array{from: ?string, date: ?string, subject: ?string, body: string}}
     */
    public static function split(string $text): array
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        $position = strpos($text, self::SEPARATOR);

        if ($position === false) {
            return ['note' => $text, 'forwarded' => null];
        }

        return [
            'note' => trim(substr($text, 0, $position)),
            'forwarded' => self::forwarded(substr($text, $position + strlen(self::SEPARATOR))),
        ];
    }

    /**
     * @param  list<string>  $references  Labels of the attachments that belong to the mail, e.g. `Image #1`
     */
    public static function html(string $text, array $references = []): string
    {
        $blocks = [];

        foreach (preg_split('/\n{2,}/', trim(str_replace("\r\n", "\n", $text))) ?: [] as $block) {
            $lines = array_values(array_filter(explode("\n", $block), fn (string $line): bool => trim($line) !== ''));

            if ($lines === []) {
                continue;
            }

            $isList = count(array_filter($lines, fn (string $line): bool => preg_match(self::BULLET, $line) === 1)) === count($lines);

            $blocks[] = $isList
                ? '<ul>' . implode('', array_map(fn (string $line): string => '<li>' . e(preg_replace(self::BULLET, '$1', $line)) . '</li>', $lines)) . '</ul>'
                : '<p>' . implode("<br>\n", array_map(fn (string $line): string => e(trim($line)), $lines)) . '</p>';
        }

        return AttachmentReferences::linkInHtml(implode("\n", $blocks), $references);
    }

    /**
     * @return array{from: ?string, date: ?string, subject: ?string, body: string}
     */
    private static function forwarded(string $text): array
    {
        $lines = explode("\n", trim($text));
        $header = ['from' => null, 'date' => null, 'subject' => null];
        $index = 0;

        // The marker line (Forwarded message, Begin forwarded message, a rule, Original Message), then the header lines.
        while ($index < count($lines) && preg_match('/^\s*(?:[-_]{3,}.*|Begin forwarded message:\s*)?$/i', $lines[$index]) === 1) {
            $index++;
        }

        $current = null;

        for (; $index < count($lines); $index++) {
            if (preg_match('/^(From|Date|Sent|Subject|To|Cc|Bcc|Reply-To):[ \t]*(.*)$/i', $lines[$index], $match) === 1) {
                $current = strtolower($match[1]);
                $key = ['sent' => 'date'][$current] ?? $current;

                if (array_key_exists($key, $header) && $header[$key] === null) {
                    $header[$key] = trim($match[2]);
                }

                continue;
            }

            if ($current !== null && trim($lines[$index]) !== '' && preg_match('/^[ \t]/', $lines[$index]) === 1) {
                continue;
            }

            break;
        }

        return [...$header, 'body' => trim(implode("\n", array_slice($lines, $index)))];
    }
}
