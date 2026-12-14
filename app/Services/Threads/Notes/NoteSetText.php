<?php

namespace App\Services\Threads\Notes;

use App\Enums\NoteSurface;
use App\Models\ThreadNote;
use App\Services\Threads\SpeakerLine;
use Illuminate\Support\Collection;

/**
 * The frozen card a note set carries and the two texts made from it: the plain list people read in the conversation
 * and the list Claude reads under its `[Yak: note set from ...]` line. Everything a person typed (body, quote, path,
 * name) is collapsed to one line and cleaned, so no note can forge a second note or a Yak line.
 *
 * @phpstan-type NoteSetCodeNote array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'code', repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, quote: string, body: string}
 * @phpstan-type NoteSetSharedFileNote array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'shared_file', artifactId: string, fileName: string, version: int, selector: string, tag: string, quote: string, body: string, elementPath?: ?string, claudeYakId?: ?string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'app', app?: ?string, path: string, selector: string, tag: string, quote: string, body: string, elementPath: ?string}
 * @phpstan-type NoteSetAppNote array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'app', app?: ?string, path: string, selector: string, tag: string, quote: string, body: string, elementPath: ?string}
 * @phpstan-type NoteSetCardNote NoteSetCodeNote|NoteSetSharedFileNote|NoteSetAppNote
 * @phpstan-type NoteSetCard array{notes: list<NoteSetCardNote>}
 */
final class NoteSetText
{
    /** The longest quote a card keeps, before the ellipsis. */
    private const int QUOTE_LIMIT = 80;

    /**
     * @param  Collection<int, ThreadNote>  $notes  ascending by number
     * @return NoteSetCard
     */
    public static function card(Collection $notes): array
    {
        $cards = [];

        foreach ($notes->sortBy('number') as $note) {
            $who = ['id' => $note->id, 'number' => $note->number, 'authorUserId' => $note->author_user_id, 'authorName' => $note->author_name];

            if ($note->surface === NoteSurface::Code) {
                $anchor = $note->codeAnchor();
                $cards[] = $who + [
                    'surface' => 'code',
                    'repo' => $anchor['repo'],
                    'path' => $anchor['path'],
                    'side' => $anchor['side'],
                    'startLine' => $anchor['startLine'],
                    'endLine' => $anchor['endLine'],
                    'quote' => self::quote($anchor['lines']),
                    'body' => $note->body,
                ];

                continue;
            }

            if ($note->surface === NoteSurface::App) {
                $anchor = $note->appAnchor();
                $cards[] = $who + [
                    'surface' => 'app',
                    'app' => $anchor['app'],
                    'path' => $anchor['path'],
                    'selector' => $anchor['selector'],
                    'tag' => $anchor['tag'],
                    'quote' => self::quote([$anchor['text']]),
                    'body' => $note->body,
                    'elementPath' => $anchor['elementPath'],
                ];

                continue;
            }

            $anchor = $note->sharedFileAnchor();
            $cards[] = $who + [
                'surface' => 'shared_file',
                'artifactId' => $anchor['artifactId'],
                'fileName' => $anchor['fileName'],
                'version' => $anchor['version'],
                'selector' => $anchor['selector'],
                'tag' => $anchor['tag'],
                'quote' => self::quote([$anchor['text']]),
                'body' => $note->body,
                'elementPath' => $anchor['elementPath'],
                'claudeYakId' => $anchor['claudeYakId'],
            ];
        }

        return ['notes' => $cards];
    }

    /**
     * What the conversation stores as the person's message. No names.
     *
     * @param  NoteSetCard  $card
     */
    public static function forPeople(array $card): string
    {
        $lines = ['Notes for Yak'];

        foreach ($card['notes'] as $note) {
            $place = match ($note['surface']) {
                'code' => self::clean($note['path']) . ', ' . self::lines($note),
                'shared_file' => self::clean($note['fileName']) . ', ' . self::element($note),
                'app' => 'Running app ' . (isset($note['app']) ? self::clean($note['app']) . ' ' : '') . self::clean($note['path']) . ', ' . self::element($note),
            };
            $lines[] = "{$note['number']}. {$place}: " . self::clean($note['body']);
        }

        return implode("\n", $lines);
    }

    /**
     * What Claude reads, in the trial's format. Names always: Claude names the person behind each note.
     *
     * @param  NoteSetCard  $card
     */
    public static function forClaude(array $card): string
    {
        $lines = ['Pinned notes:'];

        foreach ($card['notes'] as $note) {
            $quote = self::clean($note['quote']);
            $place = match ($note['surface']) {
                'code' => 'on ' . self::clean($note['path']) . ' ' . self::lines($note),
                'shared_file' => 'on shared file ' . self::clean($note['fileName']) . " (version {$note['version']}) at the " . self::clean($note['tag']) . ' element ' . self::clean(self::placeInClaudesFile($note)),
                'app' => 'on the running ' . (isset($note['app']) ? self::clean($note['app']) . ' ' : '') . 'app at page ' . self::clean($note['path']) . ', at the ' . self::clean($note['tag']) . ' element ' . self::clean($note['elementPath'] ?? $note['selector']),
            };
            $lines[] = "{$note['number']}. " . self::cleanName($note['authorName']) . ", {$place}" . ($quote === '' ? '' : " \"{$quote}\"") . ': ' . self::clean($note['body']);
        }

        return implode("\n", $lines);
    }

    /**
     * Where Claude finds the element in its own file: the `data-yak-id` its file carries, else the element's path. Yak's
     * own ids exist only in Yak's copy, so they are never named. A card without a path falls back to the selector.
     *
     * @param  NoteSetSharedFileNote  $note
     */
    private static function placeInClaudesFile(array $note): string
    {
        $claudeYakId = $note['claudeYakId'] ?? null;

        return $claudeYakId !== null ? '[data-yak-id="' . $claudeYakId . '"]' : ($note['elementPath'] ?? $note['selector']);
    }

    /**
     * The place as the conversation shows it: the file name only, and for a shared file the element.
     *
     * @param  NoteSetCardNote  $note
     */
    public static function where(array $note): string
    {
        return match ($note['surface']) {
            'shared_file' => self::clean($note['fileName']) . ' · ' . self::element($note),
            'app' => 'Running app · ' . self::element($note),
            'code' => basename($note['path']) . ', ' . self::lines($note),
        };
    }

    /**
     * The first line with text, trimmed, whitespace collapsed, at most 80 characters and then an ellipsis.
     *
     * @param  list<string>  $lines
     */
    public static function quote(array $lines): string
    {
        foreach ($lines as $line) {
            $collapsed = self::collapse($line);

            if ($collapsed !== '') {
                return mb_strlen($collapsed) > self::QUOTE_LIMIT ? mb_substr($collapsed, 0, self::QUOTE_LIMIT) . '…' : $collapsed;
            }
        }

        return '';
    }

    /**
     * The element in words: its text in quotes, or its tag when it has no text.
     *
     * @param  NoteSetSharedFileNote|NoteSetAppNote  $note
     */
    private static function element(array $note): string
    {
        $quote = self::clean($note['quote']);

        return $quote === '' ? self::clean($note['tag']) . ' element' : "“{$quote}”";
    }

    /**
     * @param  array{startLine: int, endLine: int}  $note
     */
    private static function lines(array $note): string
    {
        return $note['endLine'] > $note['startLine'] ? "lines {$note['startLine']} to {$note['endLine']}" : "line {$note['startLine']}";
    }

    private static function collapse(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_scrub($text, 'UTF-8')));
    }

    private static function clean(string $text): string
    {
        return SpeakerLine::neutralise(self::collapse($text));
    }

    private static function cleanName(string $name): string
    {
        $clean = self::collapse(str_replace(['[', ']'], '', $name));

        return $clean === '' ? SpeakerLine::UNKNOWN_SENDER : $clean;
    }
}
