<?php

use App\Channels\Slack\UserLookup;
use App\Enums\JointTestState;
use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Events\StackThresholdReached;
use App\Events\TurnCompleted;
use App\Listeners\PushTurnFinished;
use App\Mail\ThreadNoticeMail;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Push\PullRequestPush;
use App\Services\Push\PushEvent;
use App\Services\Push\PushRecipients;
use App\Services\Push\StackUsagePush;
use App\Services\Push\ThreadPush;
use App\Services\Stacks\StackReadyNotifier;
use App\Services\Stacks\StackUsage;
use App\Services\Stacks\StackUsageAlerts;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

require_once __DIR__ . '/../../Support/MessagesStackHelpers.php';

/**
 * A main thread with two sub-threads that have green pull requests, asked for by two people.
 *
 * @return array{0: Thread, 1: list<Thread>, 2: list<User>, 3: list<ThreadRepository>}
 */
function stackNewsReadyStack(): array
{
    $people = [User::factory()->create(['name' => 'Priya Example']), User::factory()->create(['name' => 'Sam Example'])];
    $root = Thread::factory()->create(['owner_user_id' => $people[0]->id, 'repo' => 'acme/app']);
    stackNewsRun($root)->task->forceFill(['started_by_user_id' => $people[0]->id])->save();
    $children = $rows = [];

    foreach ([['acme/website', 11], ['acme/docs', 12]] as $index => [$repo, $number]) {
        $children[] = $child = stackNewsChild($root, ['repo' => $repo, 'opens_pull_request' => true], $people[$index]);
        $rows[] = ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $repo, 'role' => RepositoryRole::Primary, 'pull_request_number' => $number, 'pull_request_url' => "https://github.com/{$repo}/pull/{$number}", 'pull_request_state' => 'open', 'ci_status' => 'passing']);
    }

    return [$root, $children, $people, $rows];
}

/** @return ArrayObject<int, array{event: PushEvent, people: list<string>, body: string}> every push from here on */
function stackNewsPushes(): ArrayObject
{
    $pushes = new ArrayObject;
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->andReturnUsing(function (PushEvent $event, Thread $thread, array $people, string $body) use ($pushes): int {
        $pushes->append(['event' => $event, 'people' => collect($people)->pluck('name')->sort()->values()->all(), 'body' => $body]);

        return 1;
    });
    app()->instance(ThreadPush::class, $push);

    return $pushes;
}

function stackNewsIsAnnounced(Thread $root): bool
{
    app(StackReadyNotifier::class)->check($root);

    return $root->fresh()->all_ready_notified_at !== null;
}

function stackNewsFakeSlack(): void
{
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);
    config(['yak.channels.slack.bot_token' => 'xoxb-test']);
    $lookup = Mockery::mock(UserLookup::class);
    $lookup->shouldReceive('slackUserIdFor')->andReturn('U123');
    app()->instance(UserLookup::class, $lookup);
}

it('says once that all of it is ready, to everyone who asked, when the last pull request is green', function (): void {
    Mail::fake();
    $pushes = stackNewsPushes();
    [$root, , , $rows] = stackNewsReadyStack();
    $rows[1]->update(['ci_status' => 'running']);

    expect(stackNewsIsAnnounced($root))->toBeFalse();

    // Saving the green checks looks at the stack by itself.
    $rows[1]->update(['ci_status' => 'passing']);
    expect($root->fresh()->all_ready_notified_at)->not->toBeNull();
    app(StackReadyNotifier::class)->check($root);

    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]['event'])->toBe(PushEvent::PullRequest)
        ->and($pushes[0]['people'])->toBe(['Priya Example', 'Sam Example'])
        ->and($pushes[0]['body'])->toContain('All of it is ready');
    Mail::assertSent(ThreadNoticeMail::class, 2);
});

it('says it again after new work in a sub-thread ends', function (): void {
    Mail::fake();
    $pushes = stackNewsPushes();
    [$root, $children] = stackNewsReadyStack();
    app(StackReadyNotifier::class)->check($root);

    $run = stackNewsRun($children[0], TurnState::Running);
    expect(stackNewsIsAnnounced($root))->toBeFalse();

    $run->update(['turn_state' => TurnState::Completed]);
    expect(stackNewsIsAnnounced($root))->toBeTrue()
        ->and($pushes)->toHaveCount(2);
});

it('waits for the joint test of the plan', function (): void {
    stackNewsPushes();
    [$root] = stackNewsReadyStack();
    $plan = ThreadPlan::factory()->create(['thread_id' => $root->id, 'needs_joint_test' => true, 'joint_test_state' => JointTestState::Running]);

    expect(stackNewsIsAnnounced($root))->toBeFalse();
    $plan->update(['joint_test_state' => JointTestState::Passed]);
    expect(stackNewsIsAnnounced($root))->toBeTrue();
});

it('waits while a recording of a member still fails its checks', function (): void {
    stackNewsPushes();
    [$root, $children] = stackNewsReadyStack();
    $run = stackNewsRun($children[0], attributes: ['last_result_event' => ['is_error' => false, 'walkthrough_checks_failed' => true]]);

    expect(stackNewsIsAnnounced($root))->toBeFalse();
    $run->update(['last_result_event' => ['is_error' => false]]);
    expect(stackNewsIsAnnounced($root))->toBeTrue();
});

it('waits while commits of a private stack wait for the owner', function (): void {
    Mail::fake();
    stackNewsPushes();
    [$root, $children, [$owner]] = stackNewsReadyStack();
    // The pull requests are older than the privacy, so their checks are still green.
    $root->update(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    expect(ThreadPublishGuard::hold($children[0]->fresh()))->toBeTrue()
        ->and(stackNewsIsAnnounced($root))->toBeFalse();

    $children[0]->fresh()->forceFill(['unpushed_commits_error' => null])->save();
    expect(stackNewsIsAnnounced($root))->toBeTrue();
});

it('mails what is open and what finished without a pull request', function (): void {
    Mail::fake();
    stackNewsPushes();
    [$root, $children, , $rows] = stackNewsReadyStack();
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

it('sends a Slack message with the pull requests and a button for each', function (): void {
    Mail::fake();
    stackNewsFakeSlack();
    stackNewsPushes();
    [$root, , , $rows] = stackNewsReadyStack();
    $root->forceFill(['visibility' => ThreadVisibility::Private])->save();
    $rows[0]->update(['pull_request_title' => 'Add <the> pricing page', 'additions' => 40, 'deletions' => 3]);

    app(StackReadyNotifier::class)->check($root);

    Http::assertSent(function (Request $request) use ($root): bool {
        $blocks = collect($request['blocks']);
        $text = $blocks->where('type', 'section')->pluck('text.text')->implode("\n");
        $buttons = collect($blocks->firstWhere('type', 'actions')['elements']);

        expect($request['text'])->toBe("{$root->title}: all of it is ready")
            ->and($text)->toContain("*{$root->title}: all of it is ready*", '2 pull requests are open and CI is green.', '<https://github.com/acme/website/pull/11|Add &lt;the&gt; pricing page>', "acme/website #11 · +40 \u{2212}3 · CI passed")
            ->and($buttons->pluck('text.text')->all())->toBe(['Open thread', 'View acme/website #11', 'View acme/docs #12'])
            ->and($buttons->pluck('url')->all())->toBe([route('threads.show', $root), 'https://github.com/acme/website/pull/11', 'https://github.com/acme/docs/pull/12']);

        return true;
    });
});

it('tells nobody by mail or Slack who cannot see the private stack', function (): void {
    Mail::fake();
    stackNewsFakeSlack();
    stackNewsPushes();
    [$root, , [$owner]] = stackNewsReadyStack();
    $root->forceFill(['visibility' => ThreadVisibility::Private])->save();

    app(StackReadyNotifier::class)->check($root);

    Mail::assertSent(ThreadNoticeMail::class, 1);
    Mail::assertSent(ThreadNoticeMail::class, fn (ThreadNoticeMail $mail): bool => $mail->hasTo($owner->email));
    Http::assertSentCount(1);
});

it('sends no finished message for a sub-thread, only for a thread without sub-threads', function (): void {
    $pushes = stackNewsPushes();
    [, $children] = stackNewsReadyStack();
    $owner = User::factory()->create();
    $finish = function (Thread $thread) use ($owner): void {
        $run = stackNewsRun($thread, attributes: ['driver_user_id' => $owner->id]);
        app(PushTurnFinished::class)->handleCompleted(new TurnCompleted($run));
        app(PullRequestPush::class)->opened($run->task);
    };

    $finish($children[0]);
    expect($pushes)->toHaveCount(0);

    $finish(Thread::factory()->create(['owner_user_id' => $owner->id]));
    expect($pushes)->toHaveCount(2);
});

it('asks each person about their own sub-thread only', function (): void {
    [, $children, [$first, $second]] = stackNewsReadyStack();
    $recipients = app(PushRecipients::class);

    expect(collect($recipients->forChildEscalation($children[0]))->pluck('id')->all())->toBe([$first->id])
        ->and(collect($recipients->forChildEscalation($children[1]))->pluck('id')->all())->toBe([$second->id])
        ->and(collect($recipients->forClarification($children[1]))->pluck('id')->all())->toBe([$second->id]);
});

/** A main thread of which each second turn and each second sub-thread is a usage mark. */
function stackNewsMeteredRoot(array $attributes = []): Thread
{
    Mail::fake();
    Event::fake([StackThresholdReached::class]);
    config(['yak.threads.stack_alert_turns' => 2, 'yak.threads.stack_alert_children' => 2]);

    return Thread::factory()->private(User::factory()->create())->create(['title' => 'Secret migration', ...$attributes]);
}

it('alerts the owner once for each usage mark, also when the push fails', function (): void {
    $root = stackNewsMeteredRoot();
    $push = $this->mock(StackUsagePush::class);
    $alerts = app(StackUsageAlerts::class);
    $push->shouldReceive('send')->once()->with(Mockery::on(fn (Thread $thread): bool => $thread->is($root)), 'its stack has run 2 turns. Nothing was paused.')->andThrow(new RuntimeException('push down'));
    $run = stackNewsRun($root, TurnState::Running, ['started_at' => now()->subHours(66), 'finished_at' => null]);

    expect($alerts->check($root->fresh()))->toBe([]);

    stackNewsRun($root);
    expect($alerts->check($root->fresh()))->toHaveCount(1)
        ->and($alerts->check($root->fresh()))->toBe([])
        ->and($run->fresh()->finished_at)->toBeNull();

    Mail::assertSent(ThreadNoticeMail::class, fn (ThreadNoticeMail $mail): bool => $mail->envelope()->subject === '2 turns so far: Secret migration' && str_contains($mail->render(), 'have run 2 turns'));
    Mail::assertSent(ThreadNoticeMail::class, 1);
    Event::assertDispatched(StackThresholdReached::class, fn (StackThresholdReached $event): bool => $event->threshold === 'turns' && $event->mark === 1);

    $push->shouldReceive('send')->once()->andReturn(1);
    stackNewsRun($root);
    stackNewsRun($root);
    expect($alerts->check($root->fresh()))->toHaveCount(1);
});

it('alerts for the number of sub-threads and links the thread', function (): void {
    $root = stackNewsMeteredRoot();
    Thread::factory()->child($root)->count(2)->create();

    app(StackUsageAlerts::class)->check($root);

    $mail = Mail::sent(ThreadNoticeMail::class)->sole();
    expect($mail->envelope()->subject)->toBe('2 sub-threads so far: Secret migration');
    $mail->assertSeeInHtml(route('threads.show', $root));
    Event::assertDispatched(StackThresholdReached::class, fn (StackThresholdReached $event): bool => $event->threshold === 'children');
});

it('keeps the title and the numbers out of the usage mail of a private stack that read sensitive data', function (): void {
    $root = readsSensitiveConnection(stackNewsMeteredRoot());
    stackNewsRun($root);
    stackNewsRun($root);

    app(StackUsageAlerts::class)->check($root);

    $mail = Mail::sent(ThreadNoticeMail::class)->sole();
    expect($mail->envelope()->subject)->toBe('A private thread needs you');
    $mail->assertDontSeeInHtml('Secret migration');
    $mail->assertDontSeeInHtml('2 turns');
});

it('adds up the turns, the cost and the sub-threads of the whole stack', function (): void {
    $root = Thread::factory()->create();
    $child = Thread::factory()->child($root)->create();
    foreach ([$root, $root, $child, $child, $child] as $thread) {
        stackNewsRun($thread, attributes: ['recorded_cost_usd' => 0.5]);
    }

    expect(app(StackUsage::class)->for($root))->toMatchArray(['turnCount' => 5, 'costUsd' => 2.5, 'childCount' => 1]);
});
