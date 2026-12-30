<?php

use App\Enums\ThreadKind;
use App\Enums\ToolSource;
use App\Enums\TurnState;
use App\Jobs\Threads\ChangePullRequestJob;
use App\Jobs\Threads\CheckArmedMergeJob;
use App\Jobs\Threads\FixMergeConflictsJob;
use App\Jobs\Threads\MergeAllPullRequestsJob;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\MergePullRequest;
use App\Mcp\Tools\RequestGitHubLink;
use App\Models\ArmedMerge;
use App\Models\Connection;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadDiff;
use App\Models\ThreadEvent;
use App\Models\ThreadGitHubLinkRequest;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Push\ThreadPush;
use App\Services\Threads\PullRequests\ArmedMergeNotice;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\PullRequests\ThreadPullRequestsPanel;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;

require_once __DIR__ . '/merging_helpers.php';
require_once __DIR__ . '/../../../Support/AppApiHelpers.php';

/** @return array<string, array{0: string, 1: string, 2: array<string, mixed>}> the routes of a thread's pull requests, web and app */
function prPermissionRoutes(Thread $thread, ThreadRepository $row): array
{
    $web = fn (string $name, array $more = []): string => route("threads.pull-requests.{$name}", ['thread' => $thread, ...$more]);

    // The order is invalid on purpose: only a refusal that comes before validation answers 403 or 404.
    return [
        'order' => ['putJson', $web('order'), ['order' => 'nope']],
        'fix' => ['postJson', $web('fix', ['repository' => $row->id]), []],
        'app order' => ['putJson', appThreadPath($thread, '/pull-requests/order'), ['order' => 'nope']],
        'app fix' => ['postJson', appThreadPath($thread, "/pull-requests/{$row->id}/fix"), []],
        'app merge' => ['postJson', appThreadPath($thread, '/pull-requests/merge'), []],
    ];
}

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
});

// The route binding already hides a private thread from a stranger, so only a `view` that says no by itself shows the check behind it.
it('answers a thread the person may not view like a missing one, and one they may not drive with 403', function () {
    [$owner, $thread, $row] = prMergeWorld(['role' => 'changes', 'pull_request_mergeable_state' => 'dirty', 'pull_request_author_login' => 'amorgan'], ['github_login' => 'amorgan']);
    $extra = prMergeExtraRow($thread, 8, 'acme/web', 'bbb2222');
    $headers = phoneHeadersFor($owner);
    $statuses = fn (array $routes): array => array_map(fn (array $route): int => $this->actingAs($owner)->withHeaders($headers)->json(Str::upper(Str::before($route[0], 'Json')), $route[1], $route[2])->status(), $routes);
    $routes = prPermissionRoutes($thread, $row);

    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());

    expect($statuses($routes))->toBe(array_fill_keys(array_keys($routes), 403));

    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canSee')->andReturnFalse());
    $routes += [
        'show' => ['getJson', route('threads.pull-requests.show', $thread), []],
        'app show' => ['getJson', appThreadPath($thread, '/pull-requests'), []],
    ];

    expect($statuses($routes))->toBe(array_fill_keys(array_keys($routes), 404));
    // Mark reviewed answers 403 here; a stranger gets 404 from the route binding before it.
    expect($this->actingAs($owner)->post(route('threads.pull-requests.mark-reviewed', [$thread, 7]))->status())->toBeIn([403, 404])
        ->and($row->refresh()->pull_request_reviewed_marks)->toBeNull()
        ->and([$row->merge_position, $extra->refresh()->merge_position])->toBe([1, 8]);
    Queue::assertNothingPushed();
});

it('takes no pull request or merge card of another thread through this one', function () {
    [$owner, $thread] = prMergeWorld();
    $other = Thread::factory()->create(['repo' => 'acme/web', 'owner_user_id' => $owner->id]);
    $theirRow = prMergeExtraRow($other, 9, 'acme/web', 'ccc3333');
    $theirRow->forceFill(['pull_request_mergeable_state' => 'dirty'])->save();
    $theirs = prMergeArmed($other, $theirRow, $owner, ['state' => 'paused', 'reason' => 'comment']);
    $theirOutside = prMergeArmed($other, null, $owner);
    $this->actingAs($owner);
    $row = ['thread' => $thread, 'row' => $theirRow->id];
    $card = fn (ArmedMerge $armed): array => ['thread' => $thread, 'armedMerge' => $armed->id];
    $headers = phoneHeadersFor($owner);

    expect([
        'arm' => $this->postJson(route('threads.pull-requests.armed-merge.store', $row), ['head_sha' => 'ccc3333'])->status(),
        'cancel' => $this->deleteJson(route('threads.pull-requests.armed-merge.destroy', $row))->status(),
        'address' => $this->postJson(route('threads.pull-requests.armed-merge.address', $row))->status(),
        'cancel outside' => $this->deleteJson(route('threads.armed-merges.destroy', $card($theirOutside)))->status(),
        'arm outside again' => $this->postJson(route('threads.armed-merges.again', $card($theirOutside)), ['head_sha' => 'ccc3333'])->status(),
        'fix' => $this->postJson(route('threads.pull-requests.fix', ['thread' => $thread, 'repository' => $theirRow->id]))->status(),
        'app fix' => $this->postJson(appThreadPath($thread, "/pull-requests/{$theirRow->id}/fix"), [], $headers)->status(),
    ])->each->toBe(404)
        ->and([$theirs->refresh()->state, $theirOutside->refresh()->state, ArmedMerge::query()->count()])->toBe(['paused', 'armed', 2]);
    Queue::assertNothingPushed();
});

it('marks a pull request reviewed only for a linked GitHub login, and only in this thread and its sub-threads', function () {
    [$owner, $thread, $row] = prMergeWorld(user: ['github_login' => null]);
    $sameNumber = fn (Thread $holder): ThreadRepository => ThreadRepository::factory()->for($holder)->withPullRequest(7)->create(['repo' => 'acme/web', 'pull_request_head_sha' => 'ccc3333']);
    $child = $sameNumber(Thread::factory()->child($thread)->create());
    $elsewhere = $sameNumber(Thread::factory()->create());
    $mark = fn () => $this->actingAs($owner)->postJson(route('threads.pull-requests.mark-reviewed', [$thread, 7]));

    $mark()->assertStatus(422);
    expect($row->refresh()->pull_request_reviewed_marks)->toBeNull();

    $owner->forceFill(['github_login' => 'AMorgan'])->save();
    $mark()->assertRedirect();

    expect([$row->refresh()->pull_request_reviewed_marks, $child->refresh()->pull_request_reviewed_marks, $elsewhere->refresh()->pull_request_reviewed_marks])
        ->toBe([['amorgan' => 'abc123def'], ['amorgan' => 'ccc3333'], null]);
});

it('runs every action as the teammate who clicked, never as the creator of the thread', function () {
    [, $thread, $row] = prMergeWorld(['role' => 'changes', 'pull_request_mergeable_state' => 'clean', 'ci_status' => 'passing']);
    $teammate = prMergePerson(['name' => 'Priya Nair']);
    $this->actingAs($teammate);

    foreach (['draft' => [], 'ready' => [], 'update-branch' => ['head_sha' => 'abc123def'], 'request-review' => ['reviewers' => ['ana']]] as $action => $payload) {
        $this->postJson(route("threads.pull-requests.{$action}", ['thread' => $thread, 'row' => $row->id]), $payload)->assertStatus(202);
    }

    $this->postJson(appThreadPath($thread, '/pull-requests/merge'), [], phoneHeadersFor($teammate))->assertStatus(202);
    $row->update(['pull_request_mergeable_state' => 'dirty']);
    $this->postJson(route('threads.pull-requests.fix', ['thread' => $thread, 'repository' => $row->id]))->assertStatus(202);

    expect(Queue::pushed(ChangePullRequestJob::class)->pluck('userId')->all())->toBe(array_fill(0, 4, $teammate->id))
        ->and(Queue::pushed(MergeAllPullRequestsJob::class)->sole()->userId)->toBe($teammate->id)
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->sole()->payload['actor']['name'])->toBe('Priya Nair');
    Queue::assertPushed(FixMergeConflictsJob::class, 1);
});

it('refuses an app merge from a person without a GitHub token', function () {
    [$owner, $thread] = prMergeWorld(['pull_request_mergeable_state' => 'clean', 'ci_status' => 'passing'], ['github_access_token' => null]);

    $this->postJson(appThreadPath($thread, '/pull-requests/merge'), [], phoneHeadersFor($owner))
        ->assertStatus(409)->assertJsonPath('error', 'github_token_needed');

    Queue::assertNothingPushed();
});

it('offers Open PR on a private thread to its owner alone', function () {
    $owner = User::factory()->create();
    $guest = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);
    ThreadDiff::factory()->withFiles(1)->create(['thread_id' => $thread->id]);
    $canOpen = fn (User $user): bool => app(OpenPullRequest::class)->canOpen($thread, $user);

    expect([$canOpen($owner), $canOpen($guest)])->toBe([true, false]);
});

it('shows each viewer of the panel only what they can do and whom they can ask', function () {
    config()->set('yak.channels.github.app_bot_login', 'yak-bot[bot]');
    [$owner, $thread] = prMergeWorld(['pull_request_mergeable_state' => 'dirty', 'pull_request_author_login' => 'yak-bot[bot]'], ['github_login' => 'owner', 'github_access_token' => null]);
    $thread->forceFill(['visibility' => 'private'])->save();
    $guest = User::factory()->create(['github_login' => 'guest']);
    User::factory()->create(['github_login' => 'stranger']);
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);
    $panel = function (User $viewer) use ($thread): array {
        $data = app(ThreadPullRequestsPanel::class)->build($thread, $viewer);

        return [
            'canDrive' => $data['canDrive'],
            'canAskToFix' => $data['pullRequests'][0]['canAskToFix'],
            'canConnectGitHub' => $data['pullRequests'][0]['canConnectGitHub'],
            'hasGitHubToken' => $data['hasGitHubToken'],
            'reviewers' => array_column($data['reviewerOptions'], 'login'),
        ];
    };
    $asOwner = ['canDrive' => true, 'canAskToFix' => true, 'canConnectGitHub' => true, 'hasGitHubToken' => false, 'reviewers' => ['guest']];

    expect($panel($owner))->toBe($asOwner)
        ->and($panel($guest))->toBe([...$asOwner, 'canConnectGitHub' => false, 'reviewers' => ['owner']]);

    $owner->forceFill(['github_access_token' => 'gho_owner'])->save();

    expect($panel($owner))->toBe([...$asOwner, 'canConnectGitHub' => false, 'hasGitHubToken' => true]);

    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());

    expect($panel($owner))->toMatchArray(['canDrive' => false, 'canAskToFix' => false]);
});

it('tells nothing to a person who lost sight of the thread, and names nothing of a sensitive one by email', function () {
    [$owner, $thread, $row] = prMergeWorld();
    $thread->forceFill(['visibility' => 'private'])->save();
    ThreadConnectionUse::factory()->create(['root_thread_id' => $thread->id, 'connection_id' => Connection::factory()->create(['is_sensitive' => true])->id]);
    $this->mock(ThreadPush::class)->shouldReceive('send')->once();
    $mails = [];
    Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use (&$mails): void {
        $mails[] = $text;
    });
    $paused = ['state' => 'paused', 'reason' => 'comment', 'detail' => ['author' => 'sam']];

    app(ArmedMergeNotice::class)->send(prMergeArmed($thread, $row, prMergePerson(), $paused));
    expect($mails)->toBe([]);

    app(ArmedMergeNotice::class)->send(prMergeArmed($thread, $row, $owner, $paused));
    expect($mails)->toBe(['A merge you asked Yak for needs you. ' . route('threads.show', $thread)]);
});

it('takes the identity of a research sub-thread in its parent sandbox from the turn of the parent', function () {
    [, $parent] = prMergeWorld();
    $parent->forceFill(['sandbox_container' => 'box'])->save();
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'repo' => 'acme/api', 'sandbox_container' => 'box']);
    $person = prMergePerson(['github_refresh_token' => 'ghr_token']);
    // Only the sub-thread has a turn of a person: the parent, whose `gh` it shares, has none.
    $run = TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Running, 'finished_at' => null]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'author_user_id' => $person->id, 'source' => 'thread', 'text' => 'Merge it']);
    $caller = new ToolCaller($person, $child, ToolSource::Thread);

    $merge = app(MergePullRequest::class)->handle(new Request(['number' => 7]), $caller);
    $person->forceFill(['github_refresh_token' => null])->save();
    $link = app(RequestGitHubLink::class)->handle(new Request(['reason' => 'merge it']), $caller);

    expect([$merge->isError(), $link->isError()])->toBe([true, true])
        ->and([ArmedMerge::query()->count(), ThreadGitHubLinkRequest::query()->count()])->toBe([0, 0]);
    Queue::assertNotPushed(CheckArmedMergeJob::class);
});
