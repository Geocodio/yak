<?php

namespace App\Http\Resources\Redesign;

use App\Enums\PublicTextCheckKind;
use App\Enums\PublicTextCheckState;
use App\Models\PublicTextCheck;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ActiveRequester;
use Illuminate\Support\Facades\Gate;

/**
 * The brief that waits for a person before a public sub-thread starts, as its own page shows it. The person decides on
 * the main thread: the text is sent from there, so the card posts to the main thread and checks its right to drive.
 *
 * @phpstan-import-type PublicTextCheckRow from PublicTextCheckData
 *
 * @phpstan-type PublicReview array{rootId: string, canDrive: bool, decider: ?string, waitingSince: string, checks: list<PublicTextCheckRow>}
 */
final class ThreadPublicReviewData
{
    /**
     * Null unless the sub-thread is open and its brief waits.
     *
     * @return PublicReview|null
     */
    public static function for(Thread $thread, User $viewer): ?array
    {
        if (! $thread->isChild() || ! $thread->isOpen()) {
            return null;
        }

        $checks = PublicTextCheck::query()->where('to_thread_id', $thread->id)->where('kind', PublicTextCheckKind::Brief)->where('state', PublicTextCheckState::Waiting)->orderBy('id')->get();

        if ($checks->isEmpty()) {
            return null;
        }

        $rows = [];

        foreach ($checks as $check) {
            $rows[] = PublicTextCheckData::row($check, (string) $thread->repo);
        }

        $root = $thread->rootThread();
        $canDrive = Gate::forUser($viewer)->allows('drive', $root);

        return [
            'rootId' => $root->public_id,
            'canDrive' => $canDrive,
            'decider' => $canDrive ? null : self::deciderName($thread, $root),
            'waitingSince' => $checks->first()->created_at->toIso8601String(),
            'checks' => $rows,
        ];
    }

    /** Who decides on a text for the sub-thread: the person whose request it belongs to, else the owner of the main thread. */
    public static function deciderName(Thread $thread, Thread $root): ?string
    {
        $personId = ActiveRequester::personIdFor($thread, $thread->tasks()->orderBy('id')->get());

        return ($personId === null ? null : User::query()->whereKey($personId)->value('name')) ?? $root->owner?->name;
    }
}
