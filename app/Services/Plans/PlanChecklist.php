<?php

namespace App\Services\Plans;

use App\Exceptions\StackRuleViolation;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\User;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The short list of what a person looks at before a merge: three items at most, each with a place to go and a box to tick.
 * It lives on the plan row of the main thread, which a thread with one pull request has without parts.
 */
class PlanChecklist
{
    public const int LIMIT = 3;

    public const array TARGETS = ['preview', 'files', 'pull_request', 'walkthrough', 'question'];

    public function __construct(private readonly ThreadActions $actions) {}

    /**
     * Replaces the list. The list is cut at three items.
     *
     * @param  array<string, mixed>  $input
     * @return int how many items were stored
     *
     * @throws StackRuleViolation
     */
    public function set(Thread $thread, array $input): int
    {
        if ($thread->isChild()) {
            throw new StackRuleViolation('Only the main thread sets the checklist. Put what a person must check in your result.');
        }

        $items = [];

        foreach (is_array($input['items'] ?? null) ? $input['items'] : [] as $item) {
            $text = is_array($item) ? trim((string) ($item['text'] ?? '')) : '';
            $target = is_array($item) ? ($item['target'] ?? null) : null;

            if ($text === '' || ! in_array($target, self::TARGETS, true)) {
                throw new StackRuleViolation('Every checklist item needs text and a target of ' . implode(', ', self::TARGETS) . '.');
            }

            $repo = is_array($item) && is_string($item['repo'] ?? null) && trim($item['repo']) !== '' ? trim($item['repo']) : null;
            $items[] = ['text' => Str::limit($text, 160, ''), 'target' => $target, 'repo' => $repo, 'doneAt' => null, 'doneByUserId' => null];
        }

        $items = array_slice($items, 0, self::LIMIT);

        DB::transaction(function () use ($thread, $items): void {
            $plan = ThreadPlan::query()->where('thread_id', $thread->id)->lockForUpdate()->first()
                ?? ThreadPlan::query()->create(['thread_id' => $thread->id, 'headline' => '', 'waits_for_approval' => false, 'needs_joint_test' => false]);
            $plan->forceFill(['checklist' => $items === [] ? null : $items])->save();
        });

        ThreadPageRevision::bump($thread->id);

        return count($items);
    }

    /**
     * Ticks or clears one box. Ticking a box that is ticked already keeps the first person; two people who tick at the same moment leave one tick.
     */
    public function tick(Thread $thread, int $position, bool $isDone, User $person): void
    {
        $text = DB::transaction(function () use ($thread, $position, $isDone, $person): ?string {
            $plan = ThreadPlan::query()->where('thread_id', $thread->id)->lockForUpdate()->first();
            $items = $plan->checklist ?? [];
            $index = $position - 1;

            if ($plan === null || ! isset($items[$index])) {
                return null;
            }

            $wasDone = $items[$index]['doneAt'] !== null;

            if ($wasDone === $isDone) {
                return null;
            }

            $items[$index]['doneAt'] = $isDone ? now()->toIso8601String() : null;
            $items[$index]['doneByUserId'] = $isDone ? $person->id : null;
            $plan->forceFill(['checklist' => $items])->save();

            return $items[$index]['text'];
        });

        if ($text !== null) {
            $this->actions->record($thread, $isDone ? 'checklist.ticked' : 'checklist.cleared', $person, ['text' => $text]);
            ThreadPageRevision::bump($thread->id);
        }
    }
}
