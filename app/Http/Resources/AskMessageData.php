<?php

namespace App\Http\Resources;

use App\Models\AskMessage;
use App\Models\AskPicture;
use App\Models\Connection;
use App\Models\Thread;
use App\Services\Threads\ThreadRequestStatus;
use App\Support\Markdown;
use Illuminate\Support\Collection;

/**
 * One question and its answer, for the person who asked. Mirrored by resources/js/types/ask.ts.
 *
 * @phpstan-type Progress array{id: int, state: string, activity: ?string, failure: ?string, isAccountProblem: bool, retryAt: ?string}
 * @phpstan-type Picture array{id: int, title: string, isDrawing: bool, width: int, height: int}
 * @phpstan-type StartedThread array{id: string, title: string, url: string, label: string, tone: string, repo: ?string, isPrivate: bool}
 * @phpstan-type ThreadDraft array{title: string, description: string, repo: ?string, kind: string, files: list<int>}
 * @phpstan-type Message array{id: int, state: string, activity: ?string, failure: ?string, isAccountProblem: bool, retryAt: ?string, question: string, answer: ?string, answerHtml: ?string, isNew: bool, seconds: ?float, thread: ?StartedThread, threadDraft: ?ThreadDraft, pictures: list<Picture>, attachments: list<array<string, mixed>>, pagePath: ?string, pageTitle: ?string, pageRepository: ?string, sensitiveConnections: list<string>, askedAt: string}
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
     * @return Message
     */
    public static function from(AskMessage $message): array
    {
        return self::list(collect([$message]))[0];
    }

    /**
     * The questions of one person. What their threads and connections need is read for all of them together.
     *
     * @param  Collection<int, AskMessage>  $messages
     * @return list<Message>
     */
    public static function list(Collection $messages): array
    {
        $pages = $messages->mapWithKeys(fn (AskMessage $message): array => [$message->id => preg_match('~^/threads/([\w-]+)~', (string) $message->page_path, $matches) === 1 ? $matches[1] : null])->filter();
        // A thread the person can no longer open is not named here either.
        $threads = Thread::query()->withoutVisibilityScope()->visibleTo($messages->first()?->user)
            ->where(fn ($shown) => $shown->whereKey($messages->pluck('thread_id')->filter()->unique()->all())->orWhereIn('public_id', $pages->unique()->all()))->get()->keyBy('id');
        $statusKeys = ThreadRequestStatus::keysOf(array_values($threads->map(fn (Thread $thread): int => $thread->id)->all()));
        $repositories = $threads->pluck('repo', 'public_id');
        $sensitive = Connection::withTrashed()->where('is_sensitive', true)->whereKey($messages->flatMap(fn (AskMessage $message): array => $message->sensitive_connection_ids ?? [])->unique()->all())->orderBy('name')->pluck('name', 'id');

        return array_values($messages->map(function (AskMessage $message) use ($pages, $threads, $statusKeys, $repositories, $sensitive): array {
            $thread = $threads->get((int) $message->thread_id);

            return [
                ...self::progress($message),
                'question' => $message->question,
                'answer' => $message->answer,
                'answerHtml' => $message->answer === null || $message->state->isOpen() ? null : Markdown::toHtml($message->answer),
                'isNew' => $message->isNew(),
                'seconds' => $message->answer_ms === null ? null : round($message->answer_ms / 1000, 1),
                'thread' => $thread === null ? null : self::thread($thread, ThreadRequestStatus::describe($statusKeys[$thread->id])),
                'threadDraft' => $message->thread_draft === null ? null : [...$message->thread_draft, 'files' => $message->thread_draft['files'] ?? []],
                'pictures' => array_values($message->pictures->map(fn (AskPicture $picture): array => ['id' => $picture->id, 'title' => $picture->title, 'isDrawing' => $picture->is_drawing, 'width' => $picture->width, 'height' => $picture->height])->all()),
                'attachments' => array_values($message->attachments->map(AttachmentData::from(...))->all()),
                'pagePath' => $message->page_path,
                'pageTitle' => $message->page_title,
                'pageRepository' => $repositories->get($pages->get($message->id) ?? ''),
                'sensitiveConnections' => array_values($sensitive->only($message->sensitive_connection_ids ?? [])->all()),
                'askedAt' => $message->created_at->toIso8601String(),
            ];
        })->all());
    }

    /**
     * @param  array{key: string, label: string, tone: string}  $status
     * @return StartedThread
     */
    private static function thread(Thread $thread, array $status): array
    {
        return ['id' => $thread->public_id, 'title' => $thread->title, 'url' => route('threads.show', $thread, false), 'label' => $status['label'], 'tone' => $status['tone'], 'repo' => $thread->hasRepository() ? $thread->repo : null, 'isPrivate' => $thread->isPrivate()];
    }
}
