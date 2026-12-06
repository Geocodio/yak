<?php

namespace App\Services\Threads\Notes;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\Thread;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;

/**
 * Serves the `report_note_outcome` tool: Claude says, per pinned note of the running note set, whether it did the
 * note and what it did.
 */
class NotesToolRouter implements YakToolRouter
{
    public const string BAD_INPUT_SENTENCE = 'Give note as a number from the note set, outcome as done or not_done, and a one-line summary.';

    private const int SUMMARY_LIMIT = 500;

    public function __construct(
        private readonly YakToolRouter $inner,
        private readonly ThreadNotes $notes,
    ) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        return match ($call->tool) {
            'report_note_outcome' => $this->report($thread, $call),
            default => $this->inner->handle($thread, $call),
        };
    }

    private function report(Thread $thread, YakToolCall $call): YakToolResult
    {
        $number = $call->input['note'] ?? null;
        $outcome = $call->input['outcome'] ?? null;
        $summary = $call->input['summary'] ?? null;

        if (! is_int($number) || $number < 1 || ! in_array($outcome, ['done', 'not_done'], true) || ! is_string($summary)) {
            return new YakToolResult(true, self::BAD_INPUT_SENTENCE);
        }

        $run = ThreadTurns::activeTurn($thread);

        if ($run === null) {
            return new YakToolResult(true, 'No turn is running.');
        }

        if (! $this->notes->reportOutcome($run, $number, $outcome, mb_substr(trim($summary), 0, self::SUMMARY_LIMIT))) {
            return new YakToolResult(true, "This turn has no note {$number}.");
        }

        return new YakToolResult(false, 'Recorded.');
    }
}
