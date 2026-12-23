<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

it('exposes messages, composer and notice props', function () {
    $thread = Thread::factory()->create(['blocked_reason' => ThreadBlockReason::UsageLimit]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix the bug']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id]);

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Threads/Show')
        ->has('messages', 1)
        ->where('messages.0.text', 'Fix the bug')
        ->where('composer.state', 'idle')
        ->where('notice.kind', 'usage_limit'));
});

it('sends a null notice when nothing blocks', function () {
    $thread = Thread::factory()->create();

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->has('messages', 0)
        ->where('notice', null));
});

it('refuses a hidden thread', function () {
    $thread = Thread::factory()->private()->create();

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertForbidden();
});

it('leaves the wave 0 props unchanged', function () {
    $thread = Thread::factory()->create(['title' => 'Fix the cache', 'branch' => 'yak/cache']);

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('thread.id', $thread->public_id)
        ->where('thread.title', 'Fix the cache')
        ->where('thread.branch', 'yak/cache')
        ->where('thread.visibility', 'team')
        ->where('thread.ownerSide', 'yak')
        ->has('thread.repositories')
        ->where('canDrive', true));
});

/**
 * A run with a Prompt message from $requester and a turn event, so the page lists it.
 *
 * @param  array<string, mixed>  $runAttributes
 */
function runWithEvent(Thread $thread, YakTask $task, int $sequence, ?User $requester = null, array $runAttributes = [], ?string $requesterName = null): TaskRun
{
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed', 'started_at' => now(), ...$runAttributes]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Do it', 'author_user_id' => $requester?->id, 'author_name' => $requesterName ?? $requester?->name]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);

    return $run;
}

it('marks a run with its requester and steerers once the thread is shared', function () {
    $thread = Thread::factory()->create(['shared_work_started_at' => now()->subHour()]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    [$jonas, $priya] = [User::factory()->create(['name' => 'Jonas Lund']), User::factory()->create(['name' => 'Priya Nair'])];
    $run = runWithEvent($thread, $task, 1, $jonas);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_user_id' => $priya->id, 'author_name' => 'Priya Nair', 'text' => 'Also this']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund', 'text' => 'Mine']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_name' => 'Yak', 'source' => 'system', 'text' => 'Auto']);

    $this->actingAs($jonas)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('runs.0.requester.name', 'Jonas Lund')
        ->has('runs.0.steeredBy', 1)
        ->where('runs.0.steeredBy.0.name', 'Priya Nair')
        ->where('runs.0.stoppedBy', null)
        ->where('runs.0.showsAttribution', true)
        ->where('thread.sharedWorkStartedAt', $thread->fresh()->shared_work_started_at->toIso8601String()));
});

it('leaves work from before the shared moment unmarked', function () {
    $thread = Thread::factory()->create(['shared_work_started_at' => now()]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    runWithEvent($thread, $task, 1, User::factory()->create(), ['started_at' => now()->subDay()]);

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('runs.0.showsAttribution', false));
});

it('marks nothing in a thread with one person', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    runWithEvent($thread, $task, 1, User::factory()->create());

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('runs.0.showsAttribution', false)
        ->where('thread.sharedWorkStartedAt', null));
});

it('shows who stopped a run', function () {
    $thread = Thread::factory()->create(['shared_work_started_at' => now()->subHour()]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    runWithEvent($thread, $task, 1, null, ['stopped_by_user_id' => $priya->id]);

    $this->actingAs($priya)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('runs.0.requester', null)
        ->where('runs.0.stoppedBy.name', 'Priya Nair'));
});

it('names a requester who has no Yak account by the stored name', function () {
    $thread = Thread::factory()->create(['shared_work_started_at' => now()->subHour()]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    runWithEvent($thread, $task, 1, null, [], 'Sam Example');

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('runs.0.requester.name', 'Sam Example')
        ->where('runs.0.requester.id', null)
        ->where('runs.0.requester.colour', null));
});

it('builds people for many runs with a fixed number of queries', function () {
    $countQueries = function (int $runCount): int {
        $thread = Thread::factory()->create(['shared_work_started_at' => now()->subHour()]);
        $task = YakTask::factory()->create(['thread_id' => $thread->id]);
        $viewer = User::factory()->create();

        foreach (range(1, $runCount) as $sequence) {
            $run = runWithEvent($thread, $task, $sequence, User::factory()->create(), ['stopped_by_user_id' => User::factory()->create()->id]);
            ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_user_id' => User::factory()->create()->id, 'text' => 'Also']);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($viewer)->get("/threads/{$thread->public_id}")->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    expect($countQueries(30))->toBe($countQueries(3));
});

it('a thread with one person builds its page in at most 128 queries and reads no people data', function () {
    // Somebody else started it, so the sidebar of the viewer does not count.
    $thread = Thread::factory()->create(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'created_by_user_id' => User::factory()->create()->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $viewer = User::factory()->create();
    $run = runWithEvent($thread, $task, 1, $viewer);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_user_id' => $viewer->id, 'text' => 'Also']);
    Artifact::factory()->shared()->create(['yak_task_id' => $task->id, 'task_run_id' => $run->id]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = $this->actingAs($viewer)->get("/threads/{$thread->public_id}")->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    $response->assertInertia(fn (Assert $page) => $page
        ->where('runs.0.requester', null)->where('runs.0.steeredBy', [])->where('runs.0.stoppedBy', null)
        ->where('sharedFiles.0.askedBy', []));

    expect($queries->filter(fn (string $sql): bool => str_contains($sql, 'thread_participants')))->toHaveCount(0)
        ->and($queries->filter(fn (string $sql): bool => str_contains($sql, 'from "users" where 0 = 1')))->toHaveCount(0)
        // One of them reads `thread_repository_reads`, which the visibility check of production reads with the repositories.
        ->and($queries->count())->toBeLessThanOrEqual(128);
});

it('sends the account owner name only once the thread is shared', function () {
    $owner = User::factory()->create(['name' => 'Priya Nair']);
    $thread = Thread::factory()->create(['claude_account_id' => ClaudeAccount::factory()->create(['owner_user_id' => $owner->id])->id]);
    $viewer = User::factory()->create();

    $this->actingAs($viewer)->getJson(route('threads.environment.show', $thread))->assertJsonPath('account.ownerName', null)->assertJsonPath('account.isShared', false);

    $thread->forceFill(['shared_work_started_at' => now()])->save();

    $this->actingAs($viewer)->getJson(route('threads.environment.show', $thread->refresh()))->assertJsonPath('account.ownerName', 'Priya Nair')->assertJsonPath('account.isShared', true);
});

it('says whether a listed run is the latest run of the thread, even when the latest has no events yet', function () {
    $thread = Thread::factory()->create(['shared_work_started_at' => now()->subHour()]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    runWithEvent($thread, $task, 1, $priya, ['stopped_by_user_id' => $priya->id, 'turn_state' => 'interrupted']);

    $this->actingAs($priya)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page->where('runs.0.isLatestRun', true));

    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'interrupted', 'started_at' => now()]);

    $this->actingAs($priya)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page->has('runs', 1)->where('runs.0.isLatestRun', false));
});

it('adds a web-only queue prop that the app thread payload does not carry', function () {
    $thread = Thread::factory()->create(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'runner_model' => 'sonnet', 'model' => 'sonnet', 'shared_work_started_at' => now()->subHour()]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $run = runWithEvent($thread, $task, 1, User::factory()->create());
    $run->forceFill(['turn_state' => 'running', 'finished_at' => null])->save();
    $thread->forceFill(['lock_holder' => ThreadLockHolder::Sandbox, 'lock_turn_id' => (string) $run->id])->save();
    app(ThreadTurns::class)->steer($thread, 'Then the header', $priya, null, null, 'thread', null, true);
    [, $headers] = phoneWithHeaders(['user_id' => $priya->id]);

    $this->actingAs($priya)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('queue.state', 'working')->where('queuedMessages.0.author.name', 'Priya Nair')->where('queuedMessages.0.position', 1));

    $payload = $this->getJson(appThreadPath($thread), $headers)->assertOk();

    expect($payload->json())->not->toHaveKey('queue');
});

it('sends a null queue for a thread with nothing waiting', function () {
    $thread = Thread::factory()->create(['claude_account_id' => ClaudeAccount::factory()->create()->id]);
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $viewer = User::factory()->create();

    $this->actingAs($viewer)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page->where('queue', null)->where('queuedMessages', []));
});

it('sends the redesign props with their defaults', function () {
    $thread = Thread::factory()->create();

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('board', null)
        ->where('steps', [])
        ->where('checklist', [])
        ->where('openQuestions', [])
        ->where('waitingForPlace', null)
        ->where('closedInfo', null)
        ->where('connectionRequests', [])
        ->where('automationCard', null)
        ->where('listTab', 'everyone')
        ->where('lastReadSequence', null)
        ->where('familyPullRequests', [])
        ->where('isWithoutRepository', false));
});

it('sends the steps the agent reported and the read position from before this visit', function () {
    $thread = Thread::factory()->create(['steps' => [['title' => 'Read the code', 'state' => 'done']]]);
    $viewer = User::factory()->create();
    ThreadView::factory()->create(['user_id' => $viewer->id, 'thread_id' => $thread->id, 'last_read_sequence' => 7]);

    $this->actingAs($viewer)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('steps', [['title' => 'Read the code', 'state' => 'done']])
        ->where('lastReadSequence', 7));
});
