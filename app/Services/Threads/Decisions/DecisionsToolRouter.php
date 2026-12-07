<?php

namespace App\Services\Threads\Decisions;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Exceptions\ThreadActionRefused;
use App\Models\Thread;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;

/**
 * Serves the `raise_decision` tool: Claude holds the request it is working on because it would undo what another
 * person finished earlier. Every refusal tells Claude what to do next.
 */
class DecisionsToolRouter implements YakToolRouter
{
    public const string RAISED_SENTENCE = 'Raised. Nothing changes until someone in the thread decides. Say that you raised it and end your turn.';

    public const string BAD_INPUT_SENTENCE = 'Give first_request, second_request and reason as text.';

    public const string ALONE_SENTENCE = 'Only one person has worked in this thread, so there is nothing to weigh. Go ahead with the request.';

    public const string NO_COUNTERPART_SENTENCE = 'No other person has a completed request in this thread. Go ahead with the request.';

    public const string ALREADY_OPEN_SENTENCE = 'A decision is already open in this thread. Change nothing and end your turn.';

    public const string NOT_A_REQUEST_SENTENCE = 'This turn is not a person\'s request. Go ahead.';

    public const string NOTE_SET_SENTENCE = 'A set of notes cannot be held for a decision. Handle the notes.';

    public const string NO_TURN_SENTENCE = 'No turn is running.';

    public function __construct(
        private readonly YakToolRouter $inner,
        private readonly ThreadDecisions $decisions,
    ) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        return match ($call->tool) {
            'raise_decision' => $this->raise($thread, $call),
            default => $this->inner->handle($thread, $call),
        };
    }

    private function raise(Thread $thread, YakToolCall $call): YakToolResult
    {
        $first = $call->input['first_request'] ?? null;
        $second = $call->input['second_request'] ?? null;
        $reason = $call->input['reason'] ?? null;

        if (! is_string($first) || ! is_string($second) || ! is_string($reason) || trim($reason) === '') {
            return new YakToolResult(true, self::BAD_INPUT_SENTENCE);
        }

        if (! $thread->hasSharedWork()) {
            return new YakToolResult(true, self::ALONE_SENTENCE);
        }

        $run = ThreadTurns::activeTurn($thread);

        if ($run === null) {
            return new YakToolResult(true, self::NO_TURN_SENTENCE);
        }

        try {
            $this->decisions->raiseFromClaude($thread, $run, $reason, $first);
        } catch (ThreadActionRefused $refused) {
            return new YakToolResult(true, match ($refused->errorCode) {
                'decision_open' => self::ALREADY_OPEN_SENTENCE,
                'not_a_request' => self::NOT_A_REQUEST_SENTENCE,
                'note_set' => self::NOTE_SET_SENTENCE,
                default => self::NO_COUNTERPART_SENTENCE,
            });
        }

        return new YakToolResult(false, self::RAISED_SENTENCE);
    }
}
