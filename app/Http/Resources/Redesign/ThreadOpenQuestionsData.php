<?php

namespace App\Http\Resources\Redesign;

use App\Models\Thread;
use App\Models\User;
use App\Services\Stacks\SubThreadState;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Questions the agent asked at the end of a reply that nobody answered yet: the thread's own, and those of its
 * sub-threads, which are answered on the main thread; `from` is the sub-thread's name, as its lines in the conversation use it, and `forName` is the first name of the person it asks, null for the viewer. The array shape is the source of truth for `OpenQuestion` in `resources/js/types/redesign.ts`.
 *
 * @phpstan-type OpenQuestion array{id: string, kind: 'reply'|'sub_thread', threadId: string, from: ?string, forName: ?string, questions: list<array{text: string, options: list<string>}>, canAnswer: bool}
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

        // Work that is over asks for nothing, also on the sub-thread's own page. Review work never makes it over, so it is not read.
        $asking = $subThreads->concat([$thread])->filter(fn (Thread $holder): bool => $holder->isChild() && filled($holder->open_questions));
        $over = array_filter(SubThreadState::for($asking, $viewer, reviewWork: []), fn (array $subThread): bool => in_array($subThread['state'], SubThreadState::OVER_STATES, true));
        $holders = array_filter([$thread, ...$subThreads->all()], fn (Thread $holder): bool => ! isset($over[$holder->id]));
        $askedIds = collect($holders)->flatMap(fn (Thread $holder): array => array_column($holder->open_questions ?? [], 'userId'))->filter(fn (?int $id): bool => $id !== null && $id !== $viewer->id)->unique();
        $names = $askedIds->isEmpty() ? collect() : User::query()->whereKey($askedIds)->pluck('name', 'id');
        $cards = [];

        foreach ($holders as $holder) {
            $isOwn = $holder->is($thread);
            $canAnswer = app(ThreadAccess::class)->canDrive($viewer, $holder);

            foreach ($holder->open_questions ?? [] as $entry) {
                $cards[] = [
                    'id' => $entry['id'],
                    'kind' => $isOwn ? 'reply' : 'sub_thread',
                    'threadId' => $holder->public_id,
                    'from' => $isOwn ? null : $holder->name,
                    'forName' => $names->has($entry['userId'] ?? 0) ? Str::before($names->get($entry['userId']), ' ') : null,
                    'questions' => $entry['questions'],
                    'canAnswer' => $canAnswer,
                ];
            }
        }

        return $cards;
    }
}
