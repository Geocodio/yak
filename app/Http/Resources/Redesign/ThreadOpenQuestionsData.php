<?php

namespace App\Http\Resources\Redesign;

use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Collection;

/**
 * Questions the agent asked at the end of a reply that nobody answered yet: the thread's own, and those of its
 * sub-threads, which are answered on the main thread; `from` is the sub-thread's name, as its lines in the conversation use it. The array shape is the source of truth for `OpenQuestion` in `resources/js/types/redesign.ts`.
 *
 * @phpstan-type OpenQuestion array{id: string, kind: 'reply'|'sub_thread', threadId: string, from: ?string, questions: list<array{text: string, options: list<string>}>, canAnswer: bool}
 */
final class ThreadOpenQuestionsData
{
    /**
     * @return list<OpenQuestion>
     */
    public static function for(Thread $thread, User $viewer): array
    {
        if (! $thread->isOpen()) {
            return [];
        }

        $subThreads = $thread->root_thread_id === null
            ? Thread::query()->where('root_thread_id', $thread->id)->whereNotNull('open_questions')->orderBy('id')->get()
            : new Collection;

        $cards = [];

        foreach ([$thread, ...$subThreads->all()] as $holder) {
            $isOwn = $holder->is($thread);
            $canAnswer = app(ThreadAccess::class)->canDrive($viewer, $holder);

            foreach ($holder->open_questions ?? [] as $entry) {
                $cards[] = [
                    'id' => $entry['id'],
                    'kind' => $isOwn ? 'reply' : 'sub_thread',
                    'threadId' => $holder->public_id,
                    'from' => $isOwn ? null : $holder->name,
                    'questions' => $entry['questions'],
                    'canAnswer' => $canAnswer,
                ];
            }
        }

        return $cards;
    }
}
