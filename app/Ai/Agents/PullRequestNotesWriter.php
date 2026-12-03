<?php

namespace App\Ai\Agents;

use App\DataTransferObjects\AgentSummaryParts;
use App\Facades\Prompts;
use App\Support\MarkdownText;
use Illuminate\Support\Str;
use Laravel\Ai\Attributes\Model;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Writes the "What to check" and "Verified" notes for a pull request that an older run opened, reading the
 * old description and the diff. Failures are not fatal: the caller keeps the old text.
 */
#[Provider('anthropic')]
#[Model('claude-sonnet-5-5')]
class PullRequestNotesWriter implements Agent
{
    use Promptable;

    public const int MAXIMUM_DIFF_CHARACTERS = 60000;

    public const int MAXIMUM_NOTE_CHARACTERS = 400;

    public const int MAXIMUM_ITEMS = 4;

    private const string CUT_MARKER = "\n[patch cut]";

    private const int OMITTED_LINE_RESERVE = 60;

    public function instructions(): Stringable|string
    {
        return Prompts::render('agents-pr-notes');
    }

    /**
     * The model's input: both texts inside delimiters the pull request's author cannot guess.
     *
     * @param  array<int, array<string, mixed>>  $files  the pull request's files as GitHub lists them
     */
    public static function input(string $oldDescription, array $files): string
    {
        $nonce = Str::lower(Str::random(16));

        return "<untrusted-description-{$nonce}>\n{$oldDescription}\n</untrusted-description-{$nonce}>\n\n"
            . "<untrusted-diff-{$nonce}>\n" . self::diff($files) . "\n</untrusted-diff-{$nonce}>";
    }

    /**
     * Each file with its counts and patch, cut to the character limit by shortening the largest patches first.
     * GitHub leaves the patch out of a binary or very large file; that file gets its name and counts only.
     *
     * @param  array<int, array<string, mixed>>  $files
     */
    public static function diff(array $files): string
    {
        $headings = array_map(
            fn (array $file): string => '### ' . ($file['filename'] ?? '') . ' (' . ($file['status'] ?? 'modified') . ', +' . (int) ($file['additions'] ?? 0) . ' -' . (int) ($file['deletions'] ?? 0) . ')',
            $files,
        );
        $perFile = fn (string $heading): int => mb_strlen($heading) + 3 + mb_strlen(self::CUT_MARKER);
        $kept = count($headings);

        // When the headings alone would not fit, the list of files is cut and one line says how many are left out.
        if (array_sum(array_map($perFile, $headings)) > self::MAXIMUM_DIFF_CHARACTERS) {
            $total = 0;

            foreach ($headings as $index => $heading) {
                $total += $perFile($heading);

                if ($total > self::MAXIMUM_DIFF_CHARACTERS - self::OMITTED_LINE_RESERVE) {
                    $kept = $index;

                    break;
                }
            }
        }

        $omitted = count($headings) - $kept;
        $headings = array_slice($headings, 0, $kept);
        $patches = array_map(fn (array $file): string => (string) ($file['patch'] ?? ''), array_slice($files, 0, $kept));
        $budget = self::MAXIMUM_DIFF_CHARACTERS - ($omitted > 0 ? self::OMITTED_LINE_RESERVE : 0) - array_sum(array_map($perFile, $headings));
        $limit = max(array_map('mb_strlen', $patches) ?: [0]);
        $low = 0;

        // The longest patch length that still fits: every patch longer than it is cut to it.
        if (array_sum(array_map(fn (string $patch): int => mb_strlen($patch), $patches)) > $budget) {
            $high = $limit;

            while ($low < $high) {
                $middle = intdiv($low + $high + 1, 2);

                if (array_sum(array_map(fn (string $patch): int => min(mb_strlen($patch), $middle), $patches)) <= $budget) {
                    $low = $middle;
                } else {
                    $high = $middle - 1;
                }
            }

            $limit = $low;
        }

        $sections = [];

        foreach ($headings as $index => $heading) {
            $patch = mb_strlen($patches[$index]) > $limit ? mb_substr($patches[$index], 0, $limit) . self::CUT_MARKER : $patches[$index];
            $sections[] = $patch === '' ? $heading : "{$heading}\n{$patch}";
        }

        if ($omitted > 0) {
            $sections[] = "[{$omitted} more " . ($omitted === 1 ? 'file' : 'files') . ' left out]';
        }

        return implode("\n\n", $sections);
    }

    /**
     * The notes from the model's answer: only its "What to check" and "Verified" parts, as an `AgentSummaryParts`
     * with no summary or changes. The answer is untrusted, so nothing is repaired: an item or a "Verified" text
     * that holds a token a live GitHub construct needs (`MarkdownText::isInert`), has a line that opens a code fence
     * or draws a rule, or runs past 400 characters is dropped, and at most four items stay. Null when nothing is
     * left. Em dashes become a double dash first.
     */
    public static function notes(string $answer): ?AgentSummaryParts
    {
        $parsed = AgentSummaryParts::fromMarkdown(preg_replace('/\s*—\s*/u', ' -- ', trim($answer)) ?? '');
        $items = array_slice(array_filter(self::items((string) $parsed->whatToCheck), self::isKept(...)), 0, self::MAXIMUM_ITEMS);
        $whatToCheck = $items === [] ? null : implode("\n", $items);
        $verified = trim((string) $parsed->verified);
        $verified = $verified !== '' && self::isKept($verified) ? $verified : null;

        return $whatToCheck === null && $verified === null ? null : new AgentSummaryParts('', $whatToCheck, $verified, null);
    }

    /**
     * The list items of a part: a line starting with `- ` or `* ` begins one, and the lines after it belong to it.
     * Text before the first item is dropped.
     *
     * @return array<int, string>
     */
    private static function items(string $text): array
    {
        $items = [];

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            if (str_starts_with($line, '- ') || str_starts_with($line, '* ')) {
                $items[] = $line;
            } elseif ($items !== []) {
                $items[array_key_last($items)] .= "\n{$line}";
            }
        }

        return array_map(rtrim(...), $items);
    }

    private static function isKept(string $note): bool
    {
        return mb_strlen($note) <= self::MAXIMUM_NOTE_CHARACTERS && MarkdownText::isInert($note) && ! self::hasBlockBreak($note);
    }

    /**
     * A line that opens a code fence (three or more backticks or tildes after up to three spaces) or is a
     * thematic break (three or more dashes, asterisks or underscores, spaces allowed) would reshape the
     * blocks after the note.
     */
    private static function hasBlockBreak(string $note): bool
    {
        return preg_match('/^ {0,3}(?:`{3,}|~{3,})/m', $note) === 1
            || preg_match('/^[ \t]*(?:[-*_][ \t]*){3,}$/m', $note) === 1;
    }
}
