<?php

namespace App\Mcp;

use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\ThreadTurns;

/**
 * What a wait on another thread compares: the latest turn and its state, an open question and the thread status. A
 * wait is over when the snapshot differs from the one taken at the start.
 */
class ThreadWaitState
{
    public static function of(Thread $thread): string
    {
        $fresh = Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->first() ?? $thread;
        $run = TaskRun::query()->where('thread_id', $fresh->id)->latest('id')->first();
        $turn = $run === null ? 'none' : $run->id . ':' . (in_array($run->turn_state, ThreadTurns::ACTIVE_STATES, true) ? 'running' : $run->turn_state->value . ($run->endedInError() ? '-error' : ''));

        return implode('|', [$turn, self::questionTexts($fresh) === [] ? 'no-question' : 'question', $fresh->status->value]);
    }

    /**
     * Whether there is nothing to wait for: the thread is closed, asks a question, or its latest turn has ended.
     */
    public static function isSettled(Thread $thread): bool
    {
        $fresh = Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->first() ?? $thread;
        $run = TaskRun::query()->where('thread_id', $fresh->id)->latest('id')->first();

        return ! $fresh->isOpen() || self::questionTexts($fresh) !== [] || ($run !== null && ! in_array($run->turn_state, ThreadTurns::ACTIVE_STATES, true));
    }

    /**
     * One or two lines on what happened, with no more than read_thread shows.
     */
    public static function describe(Thread $thread): string
    {
        $fresh = Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->first() ?? $thread;
        $run = TaskRun::query()->where('thread_id', $fresh->id)->latest('id')->first();
        $title = ThreadText::oneLine($fresh->title !== '' ? $fresh->title : $fresh->name);

        if (! $fresh->isOpen()) {
            return "The thread \"{$title}\" was closed.";
        }

        $questions = self::questionTexts($fresh);

        if ($questions !== []) {
            return "The thread \"{$title}\" asked a question: " . implode(' ', array_map(ThreadText::oneLine(...), $questions));
        }

        if ($run?->endedInError()) {
            return "The thread \"{$title}\" failed. Read it with read_thread and part errors.";
        }

        if ($run !== null && ! in_array($run->turn_state, ThreadTurns::ACTIVE_STATES, true)) {
            return "The thread \"{$title}\" finished a turn." . ($fresh->result_summary !== null ? "\nResult: " . ThreadText::oneLine($fresh->result_summary) : '');
        }

        return "The thread \"{$title}\" started a new turn and is still running.";
    }

    /**
     * @return list<string>
     */
    private static function questionTexts(Thread $thread): array
    {
        $texts = array_map(fn ($question): string => $question->question, $thread->headTask()?->pendingClarificationQuestions() ?? []);

        foreach ($thread->open_questions ?? [] as $round) {
            foreach ($round['questions'] as $question) {
                $texts[] = $question['text'];
            }
        }

        return $texts;
    }
}
