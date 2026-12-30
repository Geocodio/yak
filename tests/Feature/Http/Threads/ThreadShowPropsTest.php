<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadParticipant;
use App\Models\ThreadTurnMessage;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => $this->withoutVite());

/**
 * A run with a prompt message from $requester and a turn event, so the page lists it.
 *
 * @param  array<string, mixed>  $runAttributes
 */
function listedRun(Thread $thread, YakTask $task, int $sequence, ?User $requester = null, array $runAttributes = [], ?string $requesterName = null): TaskRun
{
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed', 'started_at' => now(), ...$runAttributes]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Do it', 'author_user_id' => $requester?->id, 'author_name' => $requesterName ?? $requester?->name]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);

    return $run;
}

/** @return array{Thread, YakTask} */
function shownThreadWithTask(array $state = []): array
{
    $thread = Thread::factory()->create($state);

    return [$thread, YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix the bug'])];
}

it('shows the messages, the composer, the notice and the thread', function () {
    [$thread, $task] = shownThreadWithTask(['title' => 'Fix the cache', 'branch' => 'yak/cache', 'blocked_reason' => ThreadBlockReason::UsageLimit]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id]);

    $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Threads/Show')
        ->has('messages', 1)
        ->where('messages.0.text', 'Fix the bug')
        ->where('composer.state', 'idle')
        ->where('notice.kind', 'usage_limit')
        ->where('thread.id', $thread->public_id)
        ->where('thread.title', 'Fix the cache')
        ->where('thread.branch', 'yak/cache')
        ->where('thread.visibility', 'team')
        ->where('thread.ownerSide', 'yak')
        ->has('thread.repositories')
        ->where('canDrive', true));
});

it('sends empty values for a thread where nothing happened yet', function () {
    $thread = Thread::factory()->create();

    $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->has('messages', 0)
        ->where('notice', null)
        ->where('queue', null)
        ->where('queuedMessages', [])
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
        ->where('openLog', null)
        ->where('isWithoutRepository', false));
});

it('sends the steps the agent reported and the read position from before this visit', function () {
    $thread = Thread::factory()->create(['steps' => [['title' => 'Read the code', 'state' => 'done']]]);
    $viewer = User::factory()->create();
    ThreadView::factory()->create(['user_id' => $viewer->id, 'thread_id' => $thread->id, 'last_read_sequence' => 7]);

    $this->actingAs($viewer)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('steps', [['title' => 'Read the code', 'state' => 'done']])
        ->where('lastReadSequence', 7));
});

it('answers a hidden thread with the unavailable page that says nothing about it', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['title' => 'Secret plan']);
    $this->actingAs(User::factory()->create());

    $response = $this->get(route('threads.show', $thread))->assertForbidden()->assertInertia(fn (Assert $page) => $page
        ->component('Threads/Unavailable')->where('state', 'private'));

    expect($response->getContent())->not->toContain('Secret plan');
    $this->getJson(route('threads.show', $thread))->assertNotFound();
    $this->actingAs($owner)->get(route('threads.show', $thread))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Threads/Show'));
});

it('opens the full log that the address names, only for entries and runs of this thread', function () {
    [$thread, $task] = shownThreadWithTask();
    $run = listedRun($thread, $task, 1);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 2, 'type' => 'entry']);
    $other = TaskRun::factory()->create(['thread_id' => Thread::factory()->create()->id]);
    $this->actingAs(User::factory()->create());

    $opened = fn (array $query) => $this->get(route('threads.show', [$thread, ...$query]))->viewData('page')['props']['openLog'];

    expect($opened(['log' => 2]))->toBe(['runId' => (string) $run->id, 'entryId' => 2])
        ->and($opened(['run' => $run->id]))->toBe(['runId' => (string) $run->id, 'entryId' => null])
        ->and($opened(['run' => $other->id]))->toBeNull()
        ->and($opened(['log' => 1]))->toBeNull();
});

it('marks a run with its requester and steerers once the thread is shared', function () {
    [$thread, $task] = shownThreadWithTask(['shared_work_started_at' => now()]);
    [$jonas, $priya] = [User::factory()->create(['name' => 'Jonas Lund']), User::factory()->create(['name' => 'Priya Nair'])];
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $jonas->id, 'position' => 2]);
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $priya->id, 'position' => 6]);
    // Started at the very moment the thread became shared.
    $run = listedRun($thread, $task, 1, $jonas);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_user_id' => $priya->id, 'author_name' => 'Priya Nair']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_user_id' => $priya->id, 'author_name' => 'Priya Nair']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_name' => 'Yak', 'source' => 'system']);

    $this->actingAs($jonas)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('runs.0.requester.name', 'Jonas Lund')
        ->where('runs.0.requester.firstName', 'Jonas')
        ->where('runs.0.requester.colour', 2)
        ->has('runs.0.steeredBy', 1)
        ->where('runs.0.steeredBy.0.name', 'Priya Nair')
        ->where('runs.0.steeredBy.0.colour', 1)
        ->where('runs.0.stoppedBy', null)
        ->where('runs.0.showsAttribution', true)
        ->where('thread.sharedWorkStartedAt', now()->toIso8601String()));
});

it('leaves work from before the shared moment unmarked', function () {
    [$thread, $task] = shownThreadWithTask(['shared_work_started_at' => now()]);
    listedRun($thread, $task, 1, User::factory()->create(), ['started_at' => now()->subSecond()]);

    $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('runs.0.showsAttribution', false));
});

it('names who stopped a run and a requester who has no Yak account', function () {
    [$thread, $task] = shownThreadWithTask(['shared_work_started_at' => now()->subHour()]);
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    listedRun($thread, $task, 1, null, ['stopped_by_user_id' => $priya->id], 'Sam Example');
    listedRun($thread, $task, 2);

    $this->actingAs($priya)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('runs.0.requester.name', 'Sam Example')
        ->where('runs.0.requester.id', null)
        ->where('runs.0.requester.colour', null)
        ->where('runs.0.stoppedBy.name', 'Priya Nair')
        ->where('runs.1.requester', null));
});

it('builds the people of many runs with a fixed number of queries', function () {
    $viewer = User::factory()->create();
    $countQueries = function (int $runCount) use ($viewer): int {
        [$thread, $task] = shownThreadWithTask(['shared_work_started_at' => now()->subHour()]);

        foreach (range(1, $runCount) as $sequence) {
            $run = listedRun($thread, $task, $sequence, User::factory()->create(), ['stopped_by_user_id' => User::factory()->create()->id]);
            ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_user_id' => User::factory()->create()->id]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($viewer)->get(route('threads.show', $thread))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    expect($countQueries(8))->toBe($countQueries(2));
});

it('reads no people for a thread with one person and builds its page in at most 132 queries', function () {
    // Somebody else started it, so the sidebar of the viewer does not count.
    [$thread, $task] = shownThreadWithTask(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'created_by_user_id' => User::factory()->create()->id]);
    $viewer = User::factory()->create();
    $run = listedRun($thread, $task, 1, $viewer);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_user_id' => $viewer->id]);
    Artifact::factory()->shared()->create(['yak_task_id' => $task->id, 'task_run_id' => $run->id]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = $this->actingAs($viewer)->get(route('threads.show', $thread))->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    $response->assertInertia(fn (Assert $page) => $page
        ->where('runs.0.requester', null)->where('runs.0.steeredBy', [])->where('runs.0.stoppedBy', null)
        ->where('runs.0.showsAttribution', false)
        ->where('thread.sharedWorkStartedAt', null)
        ->where('sharedFiles.0.askedBy', []));
    expect($queries->filter(fn (string $sql): bool => str_contains($sql, 'thread_participants')))->toHaveCount(0)
        ->and($queries->filter(fn (string $sql): bool => str_contains($sql, 'from "users" where 0 = 1')))->toHaveCount(0)
        ->and($queries->count())->toBeLessThanOrEqual(132);
});

it('sends the account owner name only once the thread is shared', function () {
    $owner = User::factory()->create(['name' => 'Priya Nair']);
    $thread = Thread::factory()->create(['claude_account_id' => ClaudeAccount::factory()->create(['owner_user_id' => $owner->id])->id]);
    $this->actingAs(User::factory()->create());

    $this->getJson(route('threads.environment.show', $thread))->assertJsonPath('account.ownerName', null)->assertJsonPath('account.isShared', false);

    $thread->forceFill(['shared_work_started_at' => now()])->save();

    $this->getJson(route('threads.environment.show', $thread))->assertJsonPath('account.ownerName', 'Priya Nair')->assertJsonPath('account.isShared', true);
});

it('says whether a listed run is the latest run, also when the latest has no events yet', function () {
    [$thread, $task] = shownThreadWithTask();
    listedRun($thread, $task, 1, null, ['turn_state' => 'interrupted']);
    $this->actingAs(User::factory()->create());

    $this->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page->where('runs.0.isLatestRun', true));

    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'interrupted', 'started_at' => now()]);

    $this->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page->has('runs', 1)->where('runs.0.isLatestRun', false));
});

it('adds a web-only queue prop that the app thread payload does not carry', function () {
    [$thread, $task] = shownThreadWithTask(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'runner_model' => 'sonnet', 'shared_work_started_at' => now()->subHour()]);
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $run = listedRun($thread, $task, 1, User::factory()->create(), ['turn_state' => 'running', 'finished_at' => null]);
    $thread->forceFill(['lock_holder' => ThreadLockHolder::Sandbox, 'lock_turn_id' => (string) $run->id])->save();
    app(ThreadTurns::class)->steer($thread, 'Then the header', $priya, null, null, 'thread', null, true);
    [, $headers] = phoneWithHeaders(['user_id' => $priya->id]);

    $this->actingAs($priya)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('queue.state', 'working')->where('queuedMessages.0.author.name', 'Priya Nair')->where('queuedMessages.0.position', 1));

    expect($this->getJson(appThreadPath($thread), $headers)->assertOk()->json())->not->toHaveKey('queue');
});
