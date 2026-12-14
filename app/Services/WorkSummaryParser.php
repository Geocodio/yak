<?php

namespace App\Services;

/**
 * Splits the closing summary of a turn that changed code before the branch has a pull request: the "## Summary",
 * "## What to check", "## Verified" and "## Changes" sections that the system prompt asks for.
 */
final class WorkSummaryParser
{
    /**
     * A description that a follow-up run rewrote has the same headings and belongs to {@see FollowUpSummaryParser}.
     */
    public static function isSummary(string $text): bool
    {
        return preg_match('/^##[ \t]+Summary[ \t]*\r?$/im', $text) === 1
            && preg_match('/^##[ \t]+Verified[ \t]*\r?$/im', $text) === 1
            && ! FollowUpSummaryParser::isSummary($text);
    }

    /**
     * Nothing is dropped: text without a place in the summary or the checks stays in `rest`, under its own heading.
     *
     * @return array{summary: string, checks: list<string>, rest: string}
     */
    public static function parse(string $text): array
    {
        $parts = preg_split('/^(##[ \t]+[^\r\n]+)\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $summary = [trim($parts[0])];
        $checks = [];
        $rest = [];

        for ($index = 1; $index < count($parts); $index += 2) {
            $title = strtolower(trim($parts[$index], "# \t"));
            $body = trim($parts[$index + 1]);

            if ($title === 'summary') {
                $summary[] = $body;

                continue;
            }

            if ($title === 'what to check') {
                $list = FollowUpSummaryParser::listItems($body);
                $checks = [...$checks, ...$list['items']];
                $body = $list['rest'];

                if ($body === '') {
                    continue;
                }
            }

            $rest[] = "{$parts[$index]}\n\n{$body}";
        }

        return ['summary' => trim(implode("\n\n", $summary)), 'checks' => $checks, 'rest' => trim(implode("\n\n", $rest))];
    }
}
