<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\DataTransferObjects\YakToolCall;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Jobs\Threads\CheckArmedMergeJob;
use App\Models\ArmedMerge;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\PullRequests\ArmedMerges;
use App\Services\Threads\PullRequests\ThreadPullRequestsPanel;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/merging_helpers.php';

/** A running turn that this person asked for in Yak. */
function armMergeTurn(Thread $thread, User $person): void
{
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'finished_at' => null]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'author_user_id' => $person->id, 'source' => 'thread', 'text' => 'Merge it']);
}

/** @param  array<string, mixed>  $input */
function armMergeTool(Thread $thread, array $input = []): array
{
    $result = app(YakToolRouter::class)->handle($thread->refresh(), new YakToolCall('c1', 'merge_pull_request', $input));

    return [$result->isError, $result->content];
}

beforeEach(function () {
    Http::preventStrayRequests();
    Event::fake([ThreadEventBroadcast::class]);
    Queue::fake();
});

it('arms from the menu, replaces and cancels, without a call to GitHub', function () {
    [, $thread, $row] = prMergeWorld();
    $teammate = prMergePerson(['name' => 'Priya Nair']);
    $routes = ['thread' => $thread, 'row' => $row->id];
    $this->actingAs($teammate);

    $this->postJson(route('threads.pull-requests.armed-merge.store', $routes), ['head_sha' => 'abc123def', 'keep_open' => true])
        ->assertCreated()
        ->assertJson(['state' => 'armed', 'methodLabel' => 'Squash and merge', 'headSha' => 'abc123def', 'keepsOpen' => true, 'tellsOnly' => false, 'waitsForPush' => false, 'armedBy' => ['name' => 'Priya Nair']]);

    $first = ArmedMerge::query()->sole();
    expect($first->only('method', 'source', 'user_id'))->toBe(['method' => 'squash', 'source' => 'menu', 'user_id' => $teammate->id])
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'armed_merge')->sole()->payload['state'])->toBe('armed');
    Queue::assertPushed(CheckArmedMergeJob::class, fn (CheckArmedMergeJob $job): bool => $job->armedMergeId === $first->id);
    expect(app(ThreadPullRequestsPanel::class)->build($thread, $teammate)['pullRequests'][0]['armedMerge'])->toMatchArray(['state' => 'armed', 'number' => 7, 'methodLabel' => 'Squash and merge', 'waitsForPush' => false]);

    $first->update(['state' => 'paused', 'reason' => 'commit']);
    $this->postJson(route('threads.pull-requests.armed-merge.store', $routes), ['head_sha' => 'fff999000', 'method' => 'merge'])
        ->assertCreated()->assertJson(['headSha' => 'fff999000', 'methodLabel' => 'Create a merge commit', 'keepsOpen' => true]);

    expect($first->refresh()->only('state', 'reason'))->toBe(['state' => 'cancelled', 'reason' => 'replaced']);

    $this->deleteJson(route('threads.pull-requests.armed-merge.destroy', $routes))->assertOk()->assertJson(['state' => 'cancelled', 'resolvedBy' => 'Priya Nair']);

    expect(ArmedMerge::query()->open()->count())->toBe(0);
});

it('takes a new choice for the thread over the one of the merge it replaces', function () {
    [$owner, $thread, $row] = prMergeWorld();
    prMergeArmed($thread, $row, $owner, ['keeps_open' => true, 'waits_for_review' => true]);
    $arm = fn (?string $head, ?bool $keepsOpen) => app(ArmedMerges::class)->arm($thread, $row, $owner, $head, 'squash', 'menu', keepsOpen: $keepsOpen);

    // A merge that goes on with the next push keeps waiting for the review it waited for.
    expect($arm(null, null)->only('keeps_open', 'waits_for_review', 'waits_for_push_from'))->toBe(['keeps_open' => true, 'waits_for_review' => true, 'waits_for_push_from' => 'abc123def'])
        ->and($arm('abc123def', false)->only('keeps_open', 'waits_for_review', 'waits_for_push_from'))->toBe(['keeps_open' => false, 'waits_for_review' => false, 'waits_for_push_from' => null]);
});

it('asks Yak to address what stopped the merge and arms again for the next push', function () {
    [, $thread, $row] = prMergeWorld(number: 598);
    $teammate = prMergePerson();
    prMergeArmed($thread, $row, $teammate, ['state' => 'paused', 'reason' => 'comment', 'method' => 'squash', 'source' => 'thread', 'keeps_open' => true, 'detail' => ['author' => 'sam', 'excerpt' => 'Keep the bot refusal', 'url' => 'https://github.com/acme/api/pull/598#c1']]);
    $sent = null;
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturnUsing(function (Thread $to, User $as, ThreadMessageInput $input) use (&$sent): ThreadMessageResult {
        $sent = [$to->id, $as->id, $input->text];

        return new ThreadMessageResult('sent', (string) Str::uuid(), null);
    });

    $this->actingAs($teammate)->postJson(route('threads.pull-requests.armed-merge.address', ['thread' => $thread, 'row' => $row->id]))
        ->assertCreated()->assertJson(['waitsForPush' => true, 'method' => 'squash', 'source' => 'thread', 'keepsOpen' => true]);

    expect([$sent[0], $sent[1]])->toBe([$thread->id, $teammate->id])
        ->and($sent[2])->toStartWith('Address the comment sam left on #598 after I asked to merge it: "Keep the bot refusal" (https://github.com/acme/api/pull/598#c1).')
        ->and(ArmedMerge::query()->open()->sole()->waits_for_push_from)->toBe('abc123def');
});

it('arms, pins to the next push and cancels by the tool, as the person of the turn', function (bool $isLimited) {
    [, $thread, $row] = prMergeWorld(number: 598);
    $thread->forceFill(['has_public_repo_limits' => $isLimited])->save();
    $priya = prMergePerson(['name' => 'Priya Nair', 'github_refresh_token' => 'ghr_token']);
    armMergeTurn($thread, $priya);

    [$isError, $content] = armMergeTool($thread);

    expect($isError)->toBeFalse($content)
        ->and($content)->toContain('for #598 as Priya Nair, on commit abc123d, once its checks pass')
        ->and(ArmedMerge::query()->open()->sole()->only('user_id', 'head_sha', 'source', 'thread_repository_id'))->toBe(['user_id' => $priya->id, 'head_sha' => 'abc123def', 'source' => 'thread', 'thread_repository_id' => $row->id]);

    ArmedMerge::query()->open()->sole()->update(['keeps_open' => true]);
    armMergeTool($thread, ['after_push' => true]);

    expect(ArmedMerge::query()->open()->sole()->only('head_sha', 'keeps_open'))->toBe(['head_sha' => null, 'keeps_open' => true])
        ->and(armMergeTool($thread, ['cancel' => true]))->toBe([false, 'Cancelled the merge of #598.'])
        ->and(ArmedMerge::query()->open()->count())->toBe(0);
})->with(['private' => false, 'public' => true]);

it('refuses the tool when no person asked, or the person has no GitHub account to merge with', function () {
    [, $thread] = prMergeWorld();

    [$isError, $content] = armMergeTool($thread);

    expect($isError)->toBeTrue()
        ->and($content)->toContain('Only a person who asked in Yak or Slack can have Yak merge');

    armMergeTurn($thread, User::factory()->create());
    [$isError, $content] = armMergeTool($thread);

    expect($isError)->toBeTrue()
        ->and($content)->toContain('Call request_github_link')
        ->and(ArmedMerge::query()->count())->toBe(0);
});
