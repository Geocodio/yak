<?php

namespace App\Http\Resources;

use App\Models\AskMessage;
use App\Models\AskPicture;
use App\Models\Connection;
use App\Models\Thread;
use App\Services\Threads\ThreadRequestStatus;
use App\Support\Markdown;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * One question and its answer, for the person who asked. Mirrored by resources/js/types/ask.ts.
 *
 * @phpstan-type Progress array{id: int, state: string, activity: ?string, failure: ?string, isAccountProblem: bool, retryAt: ?string}
 * @phpstan-type Picture array{id: int, title: string, isDrawing: bool, width: int, height: int}
 * @phpstan-type StartedThread array{id: string, title: string, url: string, label: string, tone: string, repo: ?string, isPrivate: bool}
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
     * The whole conversation, oldest first.
     *
     * @param  Collection<int, AskMessage>  $messages
     * @return list<array<string, mixed>>
     */
    public static function list(Collection $messages): array
    {
        $pages = $messages->mapWithKeys(fn (AskMessage $message): array => [$message->id => preg_match('~^/threads/([\w-]+)~', (string) $message->page_path, $matches) === 1 ? $matches[1] : null])->filter();
        // Only threads the person can open; the scope of the model sees to that.
        $repositories = $pages->isEmpty() ? collect() : Thread::query()->whereIn('public_id', $pages->unique()->values())->pluck('repo', 'public_id');

        $sensitive = Connection::withTrashed()->where('is_sensitive', true)->whereKey($messages->flatMap(fn (AskMessage $message): array => $message->sensitive_connection_ids ?? [])->unique()->all())->orderBy('name')->pluck('name', 'id');

        return array_values($messages->map(fn (AskMessage $message): array => self::from($message, $repositories->get($pages->get($message->id)), array_values($sensitive->only($message->sensitive_connection_ids ?? [])->all())))->all());
    }

    /**
     * @param  ?string  $pageRepository  the repository of the thread the person had open
     * @param  list<string>  $sensitiveConnections  names of those whose data the answer can hold, so its thread is private
     * @return array{id: int, state: string, activity: ?string, failure: ?string, isAccountProblem: bool, retryAt: ?string, question: string, answer: ?string, answerHtml: ?string, isNew: bool, seconds: ?float, thread: ?StartedThread, pictures: list<Picture>, pagePath: ?string, pageTitle: ?string, pageRepository: ?string, sensitiveConnections: list<string>, askedAt: string}
     */
    public static function from(AskMessage $message, ?string $pageRepository = null, array $sensitiveConnections = []): array
    {
        return [
            ...self::progress($message),
            'question' => $message->question,
            'answer' => $message->answer,
            'answerHtml' => $message->answer === null || $message->state->isOpen() ? null : Markdown::toHtml($message->answer),
            'isNew' => $message->isNew(),
            'seconds' => $message->answer_ms === null ? null : round($message->answer_ms / 1000, 1),
            'thread' => self::thread($message),
            'pictures' => array_values($message->pictures->map(fn (AskPicture $picture): array => ['id' => $picture->id, 'title' => $picture->title, 'isDrawing' => $picture->is_drawing, 'width' => $picture->width, 'height' => $picture->height])->all()),
            'pagePath' => $message->page_path,
            'pageTitle' => $message->page_title,
            'pageRepository' => $pageRepository,
            'sensitiveConnections' => $sensitiveConnections,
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

        return ['id' => $thread->public_id, 'title' => $thread->title, 'url' => route('threads.show', $thread, false), 'label' => $status['label'], 'tone' => $status['tone'], 'repo' => $thread->hasRepository() ? $thread->repo : null, 'isPrivate' => $thread->isPrivate()];
    }
}
