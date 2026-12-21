<?php

use App\Channels\Slack\UserLookup;
use App\Enums\JointTestState;
use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Listeners\PushTurnFinished;
use App\Mail\ThreadNoticeMail;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\PullRequestPush;
use App\Services\Push\PushEvent;
use App\Services\Push\PushRecipients;
use App\Services\Push\ThreadPush;
use App\Services\Stacks\StackReadyNotifier;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * A main thread with two sub-threads that open their own pull requests, asked for by two people.
 *
 * @return array{0: Thread, 1: list<Thread>, 2: list<User>, 3: list<ThreadRepository>}
 */
function readyStack(): array
{
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $sam = User::factory()->create(['name' => 'Sam Lee']);
    $root = Thread::factory()->create(['owner_user_id' => $priya->id, 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $root->id, 'started_by_user_id' => $priya->id]);
    $children = [];
    $rows = [];

    foreach ([[$priya, 'acme/website', 11], [$sam, 'acme/docs', 12]] as [$asker, $repo, $number]) {
        $child = Thread::factory()->child($root)->create(['repo' => $repo, 'opens_pull_request' => true]);
        YakTask::factory()->create(['thread_id' => $child->id, 'started_by_user_id' => $asker->id]);
        $children[] = $child;
        $rows[] = ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $repo, 'role' => RepositoryRole::Primary, 'pull_request_number' => $number, 'pull_request_url' => "https://github.com/{$repo}/pull/{$number}", 'pull_request_state' => 'open', 'ci_status' => 'passing']);
    }

    return [$root, $children, [$priya, $sam], $rows];
}

it('one all-ready message when the last pull request is open and green', function () {
    Mail::fake();
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->once()->withArgs(fn (PushEvent $event, Thread $thread, array $people, string $body): bool => $event === PushEvent::PullRequest && collect($people)->pluck('name')->sort()->values()->all() === ['Priya Shah', 'Sam Lee'] && str_contains($body, 'All of it is ready'))->andReturn(2);
    app()->instance(ThreadPush::class, $push);
    [$root, , , $rows] = readyStack();
    $rows[1]->update(['ci_status' => 'running']);

    app(StackReadyNotifier::class)->check($root);
    expect($root->fresh()->all_ready_notified_at)->toBeNull();

    $rows[1]->update(['ci_status' => 'passing']);
    app(StackReadyNotifier::class)->check($root);
    app(StackReadyNotifier::class)->check($root);

    expect($root->fresh()->all_ready_notified_at)->not->toBeNull();
    Mail::assertSent(ThreadNoticeMail::class, 2);
});

it('not before the joint test passed', function () {
    app()->instance(ThreadPush::class, Mockery::mock(ThreadPush::class)->shouldIgnoreMissing(0));
    [$root] = readyStack();
    $plan = ThreadPlan::factory()->create(['thread_id' => $root->id, 'needs_joint_test' => true, 'joint_test_state' => JointTestState::Running]);

    app(StackReadyNotifier::class)->check($root);
    expect($root->fresh()->all_ready_notified_at)->toBeNull();

    $plan->update(['joint_test_state' => JointTestState::Passed]);
    app(StackReadyNotifier::class)->check($root);
    expect($root->fresh()->all_ready_notified_at)->not->toBeNull();
});

it('not while a member shows a recording whose checks still fail', function () {
    app()->instance(ThreadPush::class, Mockery::mock(ThreadPush::class)->shouldIgnoreMissing(0));
    [$root, $children] = readyStack();
    $child = $children[0] ?? $root;
    $run = TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $child->id])->id, 'thread_id' => $child->id, 'turn_state' => TurnState::Completed, 'last_result_event' => ['is_error' => false, 'walkthrough_checks_failed' => true]]);

    app(StackReadyNotifier::class)->check($root);
    expect($root->fresh()->all_ready_notified_at)->toBeNull();

    $run->update(['last_result_event' => ['is_error' => false]]);
    app(StackReadyNotifier::class)->check($root);
    expect($root->fresh()->all_ready_notified_at)->not->toBeNull();
});

it('names a sub-thread without a change like every other place does', function () {
    Mail::fake();
    app()->instance(ThreadPush::class, Mockery::mock(ThreadPush::class)->shouldIgnoreMissing(0));
    [$root, $children, , $rows] = readyStack();
    $rows[1]->update(['pull_request_number' => null, 'pull_request_url' => null, 'pull_request_state' => null]);
    $children[1]->forceFill(['name' => 'read-the-manual-x7k2p9', 'title' => 'Read every page of the manual again'])->save();
    $children[1]->tasks()->update(['status' => TaskStatus::Success]);

    app(StackReadyNotifier::class)->check($root);

    Mail::assertSent(ThreadNoticeMail::class, function (ThreadNoticeMail $mail) use ($root, $children): bool {
        $mail->assertHasSubject("Ready for review: {$root->title}");
        $mail->assertSeeInOrderInHtml(['1 pull request is open and CI is green.', route('threads.show', $root), 'https://github.com/acme/website/pull/11', 'acme/website #11 · CI passed', route('threads.show', $children[1]), 'Read the manual', 'Needed no change']);
        $mail->assertSeeInText('Open thread in Yak: ' . route('threads.show', $root));

        return true;
    });
});

it('the Slack message carries the context and buttons to the thread and each pull request', function () {
    Mail::fake();
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);
    config(['yak.channels.slack.bot_token' => 'xoxb-test']);
    $lookup = Mockery::mock(UserLookup::class);
    $lookup->shouldReceive('slackUserIdFor')->andReturn('U123');
    app()->instance(UserLookup::class, $lookup);
    app()->instance(ThreadPush::class, Mockery::mock(ThreadPush::class)->shouldIgnoreMissing(0));
    [$root, , , $rows] = readyStack();
    $rows[0]->update(['pull_request_title' => 'Add <the> pricing page', 'additions' => 40, 'deletions' => 3]);

    app(StackReadyNotifier::class)->check($root);

    Http::assertSent(function (HttpRequest $request) use ($root): bool {
        $blocks = collect($request['blocks']);
        $text = $blocks->where('type', 'section')->pluck('text.text')->implode("\n");
        $buttons = collect($blocks->firstWhere('type', 'actions')['elements']);

        return $request['text'] === "{$root->title}: all of it is ready"
            && str_contains($text, "*{$root->title}: all of it is ready*")
            && str_contains($text, '2 pull requests are open and CI is green.')
            && str_contains($text, '<https://github.com/acme/website/pull/11|Add &lt;the&gt; pricing page>')
            && str_contains($text, "acme/website #11 · +40 \u{2212}3 · CI passed")
            && $buttons->pluck('text.text')->all() === ['Open thread', 'View acme/website #11', 'View acme/docs #12']
            && $buttons->pluck('url')->all() === [route('threads.show', $root), 'https://github.com/acme/website/pull/11', 'https://github.com/acme/docs/pull/12'];
    });
});

it('the Slack message of a private stack carries no blocks', function () {
    Mail::fake();
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);
    config(['yak.channels.slack.bot_token' => 'xoxb-test']);
    $lookup = Mockery::mock(UserLookup::class);
    $lookup->shouldReceive('slackUserIdFor')->andReturn('U123');
    app()->instance(UserLookup::class, $lookup);
    app()->instance(ThreadPush::class, Mockery::mock(ThreadPush::class)->shouldIgnoreMissing(0));
    [$root] = readyStack();
    $root->forceFill(['visibility' => ThreadVisibility::Private])->save();

    app(StackReadyNotifier::class)->check($root);

    Http::assertSent(fn (HttpRequest $request): bool => $request['text'] === 'A sub-thread of a private thread needs you. Open Yak to see it.');
    Http::assertNotSent(fn (HttpRequest $request): bool => isset($request['blocks']) || str_contains((string) $request['text'], $root->title));
});

it('new work can trigger it again', function () {
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->twice()->andReturn(1);
    app()->instance(ThreadPush::class, $push);
    [$root, $children, , $rows] = readyStack();

    app(StackReadyNotifier::class)->check($root);
    // A new correction runs in a sub-thread, so it is not ready, and its end makes it ready again.
    $run = TaskRun::factory()->create(['thread_id' => $children[0]->id, 'turn_state' => TurnState::Running]);
    app(StackReadyNotifier::class)->check($root);
    expect($root->fresh()->all_ready_notified_at)->toBeNull();

    $run->update(['turn_state' => TurnState::Completed]);
    app(StackReadyNotifier::class)->check($root);

    expect($root->fresh()->all_ready_notified_at)->not->toBeNull();
});

it('is not ready while commits of a sub-thread wait for the owner', function () {
    app()->instance(ThreadPush::class, Mockery::mock(ThreadPush::class)->shouldIgnoreMissing(0));
    [$root, $children, [$priya]] = readyStack();
    // The pull requests are older than the privacy, so their CI is still green.
    $root->update(['visibility' => 'private', 'owner_user_id' => $priya->id]);
    expect(ThreadPublishGuard::hold($children[0]->fresh()))->toBeTrue();

    app(StackReadyNotifier::class)->check($root);
    expect($root->fresh()->all_ready_notified_at)->toBeNull();

    $children[0]->fresh()->forceFill(['unpushed_commits_error' => null])->save();
    app(StackReadyNotifier::class)->check($root);
    expect($root->fresh()->all_ready_notified_at)->not->toBeNull();
});

it('a pull request saved with green CI checks the stack by itself', function () {
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->once()->andReturn(1);
    app()->instance(ThreadPush::class, $push);
    [$root, , , $rows] = readyStack();
    $rows[1]->update(['ci_status' => 'running']);
    $rows[1]->update(['ci_status' => 'passing']);

    expect($root->fresh()->all_ready_notified_at)->not->toBeNull();
});

it('a sub-thread sends no finished message of its own', function () {
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->never();
    app()->instance(ThreadPush::class, $push);
    [, $children] = readyStack();
    $task = $children[0]->tasks()->first();
    $run = TaskRun::factory()->create(['thread_id' => $children[0]->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Completed, 'driver_user_id' => $task->started_by_user_id]);

    app(PushTurnFinished::class)->handleCompleted(new TurnCompleted($run));
    app(PullRequestPush::class)->opened($task);
});

it('a thread without sub-threads sends the same messages as before', function () {
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->twice()->andReturn(1);
    app()->instance(ThreadPush::class, $push);
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['owner_user_id' => $owner->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Completed, 'driver_user_id' => $owner->id]);

    app(PushTurnFinished::class)->handleCompleted(new TurnCompleted($run));
    app(PullRequestPush::class)->opened($task);
});

it('each asker gets needs-you for their own request only', function () {
    [$root, $children, [$priya, $sam]] = readyStack();
    $recipients = app(PushRecipients::class);

    expect(collect($recipients->forChildEscalation($children[0]))->pluck('id')->all())->toBe([$priya->id])
        ->and(collect($recipients->forChildEscalation($children[1]))->pluck('id')->all())->toBe([$sam->id])
        ->and(collect($recipients->forClarification($children[1]))->pluck('id')->all())->toBe([$sam->id]);
});
