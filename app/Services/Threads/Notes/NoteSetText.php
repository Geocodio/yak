<?php

namespace App\Services\Threads\Notes;

use App\Models\ThreadNote;
use App\Services\Threads\SpeakerLine;
use Illuminate\Support\Collection;

/**
 * The frozen card a note set carries and the two texts made from it: the plain list people read in the conversation
 * and the list Claude reads under its `[Yak: note set from ...]` line. Everything a person typed (body, quote, path,
 * name) is collapsed to one line and cleaned, so no note can forge a second note or a Yak line.
 *
 * @phpstan-type NoteSetCardNote array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'code', repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, quote: string, body: string}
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
            $cards[] = [
                'id' => $note->id,
                'number' => $note->number,
                'authorUserId' => $note->author_user_id,
                'authorName' => $note->author_name,
                'surface' => 'code',
                'repo' => $note->anchor['repo'],
                'path' => $note->anchor['path'],
                'side' => $note->anchor['side'],
                'startLine' => $note->anchor['startLine'],
                'endLine' => $note->anchor['endLine'],
                'quote' => self::quote($note->anchor['lines']),
                'body' => $note->body,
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
        $lines = ['Notes for Claude'];

        foreach ($card['notes'] as $note) {
            $lines[] = "{$note['number']}. " . self::clean($note['path']) . ', ' . self::lines($note) . ': ' . self::clean($note['body']);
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
            $lines[] = "{$note['number']}. " . self::cleanName($note['authorName']) . ', on ' . self::clean($note['path']) . ' ' . self::lines($note) . ($quote === '' ? '' : " \"{$quote}\"") . ': ' . self::clean($note['body']);
        }

        return implode("\n", $lines);
    }

    /**
     * The place as the conversation shows it: the file name only.
     *
     * @param  array{path: string, startLine: int, endLine: int}  $note
     */
    public static function where(array $note): string
    {
        return basename($note['path']) . ', ' . self::lines($note);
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
