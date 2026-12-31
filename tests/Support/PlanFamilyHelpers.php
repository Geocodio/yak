<?php

use App\Enums\TurnState;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;

require_once __DIR__ . '/PlanHelpers.php';

/**
 * A started plan made from rows alone, without spawning: one sub-thread for each key, its turn ended.
 *
 * @param  list<string>  $keys  parts in merge order
 * @param  array<string, mixed>  $plan
 * @return array{parent: Thread, plan: ThreadPlan, priya: User, children: array<string, Thread>}
 */
function builtPlan(array $keys = ['api', 'site'], array $plan = [], bool $hasPullRequests = true, array $parentAttributes = []): array
{
    $parent = planParent($parentAttributes);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $record = ThreadPlan::factory()->create(['thread_id' => $parent->id, 'headline' => 'Add the export', 'started_at' => now(), 'requested_by_user_id' => $priya->id]);
    $children = [];
    $account = ClaudeAccount::factory()->create();

    foreach ($keys as $index => $key) {
        $child = Thread::factory()->child($parent)->create(['name' => $key, 'branch' => "yak/plan/{$key}", 'claude_account_id' => $account->id, 'opens_pull_request' => true]);
        $repository = ThreadRepository::factory()->state(['thread_id' => $child->id, 'repo' => 'acme/app', 'merge_position' => $index + 1, 'last_pushed_sha' => "first-{$key}"]);
        ($hasPullRequests ? $repository->withPullRequest($index + 1) : $repository)->create();
        $task = YakTask::factory()->create(['thread_id' => $child->id]);
        TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Completed]);
        ThreadPlanPart::factory()->create(['thread_plan_id' => $record->id, 'key' => $key, 'name' => ucfirst($key), 'position' => $index + 1, 'child_thread_id' => $child->id]);
        $children[$key] = $child;
    }

    // Set after the rows exist, so that saving a pull request does not start the test of all parts by itself.
    $record->forceFill($plan)->save();

    return ['parent' => $parent, 'plan' => $record->refresh(), 'priya' => $priya, 'children' => $children];
}

/**
 * The children of a main thread by their name.
 *
 * @return array<string, Thread>
 */
function partThreads(Thread $parent): array
{
    return Thread::query()->where('parent_thread_id', $parent->id)->orderBy('id')->get()->keyBy('name')->all();
}

/**
 * @return list<string> each stored action as "name kind"
 */
function threadActions(Thread $thread): array
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->orderBy('sequence')->get()
        ->map(fn (ThreadEvent $event): string => "{$event->payload['actor']['name']} {$event->payload['kind']}")->all();
}
