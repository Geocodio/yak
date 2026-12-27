<?php

namespace App\Http\Resources;

use App\Models\AskMessage;
use App\Services\Threads\ThreadRequestStatus;
use App\Support\Markdown;
use Illuminate\Support\Facades\Gate;

/**
 * One question and its answer, for the person who asked. Mirrored by resources/js/types/ask.ts.
 *
 * @phpstan-type Progress array{id: int, state: string, activity: ?string, failure: ?string, isAccountProblem: bool, retryAt: ?string}
 * @phpstan-type StartedThread array{id: string, title: string, url: string, label: string, tone: string}
 */
final class AskMessageData
{
    /**
     * How far a question is, without any of its text.
     *
     * @return Progress
     */
    public static function progress(AskMessage $message): array
    {
        return [
            'id' => $message->id,
            'state' => $message->state->value,
            'activity' => $message->activity,
            'failure' => $message->failure?->sentence(),
            'isAccountProblem' => $message->failure?->isAboutAccount() ?? false,
            'retryAt' => $message->retry_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{id: int, state: string, activity: ?string, failure: ?string, isAccountProblem: bool, retryAt: ?string, question: string, answer: ?string, answerHtml: ?string, isNew: bool, seconds: ?float, thread: ?StartedThread, pagePath: ?string, pageTitle: ?string, askedAt: string}
     */
    public static function from(AskMessage $message): array
    {
        return [
            ...self::progress($message),
            'question' => $message->question,
            'answer' => $message->answer,
            'answerHtml' => $message->answer === null || $message->state->isOpen() ? null : Markdown::toHtml($message->answer),
            'isNew' => $message->isNew(),
            'seconds' => $message->answer_ms === null ? null : round($message->answer_ms / 1000, 1),
            'thread' => self::thread($message),
            'pagePath' => $message->page_path,
            'pageTitle' => $message->page_title,
            'askedAt' => $message->created_at->toIso8601String(),
        ];
    }

    /**
     * @return ?StartedThread
     */
    private static function thread(AskMessage $message): ?array
    {
        $thread = $message->thread;

        // A thread the person can no longer open is not named here either.
        if ($thread === null || ! Gate::forUser($message->user)->allows('view', $thread)) {
            return null;
        }

        $status = ThreadRequestStatus::for($thread);

        return ['id' => $thread->public_id, 'title' => $thread->title, 'url' => route('threads.show', $thread, false), 'label' => $status['label'], 'tone' => $status['tone']];
    }
}
