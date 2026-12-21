<?php

namespace App\Http\Resources;

use App\Models\Thread;
use App\Models\ThreadAllowance;
use App\Models\User;
use App\Services\Threads\Holds\HoldAnswerers;

/**
 * The statements people allowed in a thread: `allowances` holds the ones that count now, `endedAllowances` the ones
 * a new Claude session ended, which the conversation lists under that session. Mirrored by `ThreadAllowance` in
 * resources/js/types/threads.ts.
 *
 * @phpstan-import-type HoldPerson from StepHoldData
 *
 * @phpstan-type AllowanceProp array{id: string, scope: string, by: HoldPerson|null, at: ?string, canRemove: bool}
 * @phpstan-type EndedAllowanceProp array{id: string, scope: string, by: HoldPerson|null}
 */
final class ThreadAllowanceData
{
    /** How many ended allowances the page carries. */
    public const int ENDED_SHOWN = 20;

    /**
     * Every allowance comes from the answer to a held step, so a thread without one has none and asks nothing.
     *
     * @return array{allowances: list<AllowanceProp>, endedAllowances: list<EndedAllowanceProp>}
     */
    public static function for(Thread $thread, User $viewer, bool $hasHolds): array
    {
        $allowances = $hasHolds ? ThreadAllowance::query()->where('thread_id', $thread->id)->whereNull('removed_at')->orderBy('id')->get() : collect();

        if ($allowances->isEmpty()) {
            return ['allowances' => [], 'endedAllowances' => []];
        }

        $person = PersonRefData::resolver($thread);
        $people = User::query()->whereIn('id', $allowances->pluck('user_id')->unique()->all())->get()->keyBy('id');
        $canRemove = HoldAnswerers::canAnswer($thread, $viewer);
        $active = $allowances->filter(fn (ThreadAllowance $allowance): bool => $allowance->ended_at === null);
        // The latest ended ones only: every new session ends the allowances of the one before.
        $ended = $allowances->filter(fn (ThreadAllowance $allowance): bool => $allowance->ended_at !== null)->sortByDesc('id')->take(self::ENDED_SHOWN)->sortBy('id');

        return [
            'allowances' => array_values($active->map(fn (ThreadAllowance $allowance): array => [
                'id' => $allowance->public_id,
                'scope' => $allowance->scope,
                'by' => $person($people->get($allowance->user_id)),
                'at' => $allowance->created_at?->toIso8601String(),
                'canRemove' => $canRemove,
            ])->all()),
            'endedAllowances' => array_values($ended->map(fn (ThreadAllowance $allowance): array => [
                'id' => $allowance->public_id,
                'scope' => $allowance->scope,
                'by' => $person($people->get($allowance->user_id)),
            ])->all()),
        ];
    }
}
