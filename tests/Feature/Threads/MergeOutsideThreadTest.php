<?php

use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\GitHubVisibility;
use App\Enums\ToolSource;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Threads\CheckArmedMergeJob;
use App\Jobs\Threads\CloseEndedThreadJob;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\MergePullRequest;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\ReviewAddressRound;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\PullRequests\ArmedMerges;
use App\Services\Threads\PullRequests\ThreadPullRequestsPanel;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';
require_once __DIR__ . '/../../Support/ReviewAddressHelpers.php';

/** @return array{0: Thread, 1: User} a thread in acme/api whose running turn Priya asked for */
function outsideMergeWorld(): array
{
    $priya = User::factory()->create(['name' => 'Priya Nair', 'github_id' => 77, 'github_login' => 'priya', 'github_access_token' => 'ghu_token', 'github_refresh_token' => 'ghr_token', 'github_access_token_expires_at' => null, 'github_linked_at' => now()]);
    $thread = Thread::factory()->create(['repo' => 'acme/api', 'created_by_user_id' => $priya->id, 'owner_user_id' => $priya->id]);
    ThreadRepository::factory()->for($thread)->withPullRequest(598)->create(['repo' => 'acme/api', 'pull_request_head_sha' => 'abc123def']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running, 'agent_finished_at' => null, 'finished_at' => null]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'author_user_id' => $priya->id, 'source' => 'thread', 'text' => 'Merge the others too']);

    foreach (['acme/api', 'acme/web'] as $repo) {
        RemoteRead::put("merge-settings:{$repo}", ['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => false]);
    }

    return [$thread, $priya];
}

/** @param  array<string, mixed>  $input */
function askOutsideMerge(Thread $thread, User $person, array $input): Response
{
    return app(MergePullRequest::class)->handle(new Request($input), new ToolCaller($person, $thread, ToolSource::Thread));
}

/** @param  array<string, mixed>  $pullRequest */
function outsideMergeAnswer(array $pullRequest = [], string $permission = 'WRITE'): array
{
    return ['data' => ['repository' => ['viewerPermission' => $permission, 'pullRequest' => [
        'id' => 'PR_42', 'state' => 'OPEN', 'isDraft' => false, 'headRefOid' => 'fed456abc', 'mergeStateStatus' => 'CLEAN', 'reviewDecision' => null, 'viewerCanMergeAsAdmin' => false,
        'baseRef' => ['branchProtectionRule' => null],
        'latestOpinionatedReviews' => ['nodes' => []],
        'comments' => ['nodes' => []],
        'reviews' => ['nodes' => []],
        'commits' => ['nodes' => [['commit' => ['statusCheckRollup' => ['contexts' => ['nodes' => [
            ['__typename' => 'CheckRun', 'name' => 'tests', 'status' => 'COMPLETED', 'conclusion' => 'SUCCESS', 'detailsUrl' => 'https://ci.example/1', 'isRequired' => true],
        ]]]]]]],
        ...$pullRequest,
    ]]]];
}

function checkOutsideMerge(): ArmedMerge
{
    $armed = ArmedMerge::query()->latest('id')->firstOrFail();
    app()->call([new CheckArmedMergeJob($armed->id), 'handle']);

    return $armed->refresh();
}

beforeEach(function () {
    Http::preventStrayRequests();
    Event::fake([ThreadEventBroadcast::class]);
    Mail::fake();
    Queue::fake([CheckArmedMergeJob::class, CloseEndedThreadJob::class, RefreshPullRequestMergeabilityJob::class, RefreshSiblingBlocksJob::class]);
});

it('merges the pull request of another thread as the person, and shows the card where they asked', function (bool $isSubThread) {
    [$thread, $priya] = outsideMergeWorld();
    $other = Thread::factory()->create(['repo' => 'acme/api', ...($isSubThread ? ['parent_thread_id' => $thread->id, 'root_thread_id' => $thread->id] : [])]);
    $row = ThreadRepository::factory()->for($other)->withPullRequest(42)->create(['repo' => 'acme/api', 'pull_request_url' => 'https://github.com/acme/api/pull/42', 'pull_request_head_sha' => 'fed456abc']);

    $response = askOutsideMerge($thread, $priya, ['number' => 42]);

    expect((string) $response->content())->toContain('for acme/api#42 as Priya Nair, on commit fed456a')
        ->and(ArmedMerge::query()->sole()->only('thread_id', 'thread_repository_id', 'head_sha', 'user_id'))->toBe(['thread_id' => $thread->id, 'thread_repository_id' => $row->id, 'head_sha' => 'fed456abc', 'user_id' => $priya->id])
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'armed_merge')->latest('id')->first()->payload)->toMatchArray(['isOutside' => true, 'repo' => 'acme/api', 'number' => 42]);

    $menu = collect(app(ThreadPullRequestsPanel::class)->build($other, $priya)['pullRequests'])->firstWhere('number', 42);
    expect($menu['armedMerge'])->toMatchArray(['state' => 'armed', 'isOutside' => false]);

    Http::fake(['api.github.com/graphql' => Http::response(outsideMergeAnswer()), 'api.github.com/repos/acme/api/pulls/42/merge' => Http::response(['merged' => true])]);

    expect(checkOutsideMerge()->state)->toBe('merged')
        ->and($row->refresh()->pull_request_state)->toBe('merged')
        ->and($row->merged_by_user_id)->toBe($priya->id);
    Queue::assertPushed(CloseEndedThreadJob::class);
})->with(['a sub-thread' => true, 'a thread of its own' => false]);

it('merges a pull request that no thread holds, at the head the first check finds', function () {
    [$thread, $priya] = outsideMergeWorld();
    $rows = ThreadRepository::query()->count();

    expect((string) askOutsideMerge($thread, $priya, ['repo' => 'acme/web', 'number' => 42])->content())->toContain('for acme/web#42 as Priya Nair, on its current commit');
    expect(ThreadEvent::query()->where('type', 'armed_merge')->latest('id')->first()->payload)->toMatchArray(['rowId' => 0, 'waitsForPush' => false, 'isOutside' => true, 'url' => 'https://github.com/acme/web/pull/42']);
    Http::assertNothingSent();

    Http::fake(['api.github.com/graphql' => Http::response(outsideMergeAnswer()), 'api.github.com/repos/acme/web/pulls/42/merge' => Http::response(['merged' => true])]);
    $armed = checkOutsideMerge();

    expect($armed->only('state', 'head_sha'))->toBe(['state' => 'merged', 'head_sha' => 'fed456abc'])
        ->and(ThreadRepository::query()->count())->toBe($rows);
    Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT' && $request['sha'] === 'fed456abc' && $request->hasHeader('Authorization', 'Bearer ghu_token'));
});

it('keeps the rules for a pull request that no thread holds', function (array $pullRequest, string $state, string $reason) {
    [$thread, $priya] = outsideMergeWorld();
    askOutsideMerge($thread, $priya, ['repo' => 'acme/web', 'number' => 42]);
    Http::fake(['api.github.com/graphql' => Http::response(outsideMergeAnswer($pullRequest))]);

    $armed = checkOutsideMerge();

    expect($armed->only('state', 'reason'))->toBe(['state' => $state, 'reason' => $reason]);
    Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'PUT');
})->with([
    'an approval is required' => [['reviewDecision' => 'REVIEW_REQUIRED', 'viewerCanMergeAsAdmin' => true], 'held', 'approval_needed'],
    'a conflict' => [['mergeStateStatus' => 'DIRTY'], 'held', 'conflicts'],
    'already merged' => [['state' => 'MERGED'], 'cancelled', 'merged_elsewhere'],
]);

it('says so when the person may not merge there or GitHub does not show it', function (array $answer, string $message) {
    [$thread, $priya] = outsideMergeWorld();
    askOutsideMerge($thread, $priya, ['repo' => 'acme/web', 'number' => 42]);
    Http::fake(['api.github.com/graphql' => Http::response($answer)]);

    $armed = checkOutsideMerge();

    expect($armed->state)->toBe('failed')->and($armed->detail['message'])->toBe($message);
    Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'PUT');
})->with([
    'read access' => [fn () => outsideMergeAnswer(permission: 'READ'), 'Priya Nair may not merge in acme/web.'],
    'not found' => [fn () => ['data' => ['repository' => null], 'errors' => [['type' => 'NOT_FOUND', 'message' => 'Could not resolve']]], "GitHub does not show acme/web#42 to Priya Nair, or Yak's GitHub app is not installed there."],
]);

it('keeps merges of different pull requests without a thread apart', function () {
    [$thread, $priya] = outsideMergeWorld();
    askOutsideMerge($thread, $priya, ['repo' => 'acme/web', 'number' => 42]);
    askOutsideMerge($thread, $priya, ['repo' => 'acme/web', 'number' => 43]);
    askOutsideMerge($thread, $priya, ['repo' => 'acme/web', 'number' => 42]);
    expect(ArmedMerge::query()->open()->pluck('pull_request_number')->sort()->values()->all())->toBe([42, 43]);

    expect((string) askOutsideMerge($thread, $priya, ['repo' => 'acme/web', 'number' => 42, 'cancel' => true])->content())->toBe('Cancelled the merge of acme/web#42.')
        ->and(ArmedMerge::query()->open()->sole()->pull_request_number)->toBe(43);
});

it('does not cancel a merge that somebody else asked for in another thread', function () {
    [$thread, $priya] = outsideMergeWorld();
    app(ArmedMerges::class)->arm(Thread::factory()->create(), ArmedMerge::rowWithoutThread('acme/web', 42), User::factory()->create(), null, null, 'thread');

    expect(askOutsideMerge($thread, $priya, ['repo' => 'acme/web', 'number' => 42, 'cancel' => true])->isError())->toBeTrue()
        ->and(ArmedMerge::query()->open()->count())->toBe(1);
});

it('refuses a repository that is not owner/name, and a push that cannot reach the pull request', function (array $input) {
    [$thread, $priya] = outsideMergeWorld();

    expect(askOutsideMerge($thread, $priya, $input)->isError())->toBeTrue()
        ->and(ArmedMerge::query()->count())->toBe(0);
})->with([
    'a path' => [['repo' => 'acme/web/../../user', 'number' => 42]],
    'dots' => [['repo' => 'acme/..', 'number' => 42]],
    'no number' => [['number' => 0]],
    'after a push' => [['repo' => 'acme/web', 'number' => 42, 'after_push' => true]],
]);

it('cancels from the card, and merges anyway at the commit the card showed', function () {
    [$thread, $priya] = outsideMergeWorld();
    $armed = ArmedMerge::factory()->paused()->create(['thread_id' => $thread->id, 'thread_repository_id' => null, 'repo' => 'acme/web', 'pull_request_number' => 42, 'user_id' => $priya->id, 'keeps_open' => true]);

    $again = $this->actingAs($priya)
        ->postJson(route('threads.armed-merges.again', ['thread' => $thread, 'armedMerge' => $armed->id]), ['head_sha' => 'fed456abc'])
        ->assertCreated()->assertJsonPath('headSha', 'fed456abc')->assertJsonPath('state', 'armed')->assertJsonPath('keepsOpen', true)->json('id');
    expect($armed->refresh()->reason)->toBe('replaced');

    $elsewhere = Thread::factory()->create(['owner_user_id' => $priya->id, 'created_by_user_id' => $priya->id]);
    $this->deleteJson(route('threads.armed-merges.destroy', ['thread' => $elsewhere, 'armedMerge' => $again]))->assertNotFound();
    $this->deleteJson(route('threads.armed-merges.destroy', ['thread' => $thread, 'armedMerge' => $again]))->assertOk()->assertJsonPath('state', 'cancelled');
});

it('leaves a merge that somebody else asked for alone, because GitHub has not said yet that this person may merge', function () {
    [$thread, $priya] = outsideMergeWorld();
    $other = Thread::factory()->create(['repo' => 'acme/api']);
    $row = ThreadRepository::factory()->for($other)->withPullRequest(42)->create(['repo' => 'acme/api', 'pull_request_url' => 'https://github.com/acme/api/pull/42', 'pull_request_head_sha' => 'fed456abc']);
    $theirs = app(ArmedMerges::class)->arm($other, $row, User::factory()->create(), 'fed456abc', 'squash', 'menu');

    askOutsideMerge($thread, $priya, ['number' => 42]);
    Http::fake(['api.github.com/graphql' => Http::response(outsideMergeAnswer(permission: 'READ'))]);

    expect(checkOutsideMerge()->state)->toBe('failed')
        ->and($theirs->refresh()->state)->toBe('armed');
});

it('uses and tells nothing of a thread that the person cannot see', function () {
    [$thread, $priya] = outsideMergeWorld();
    $hidden = Thread::factory()->create(['repo' => 'acme/api', 'visibility' => 'private', 'owner_user_id' => User::factory()->create()->id]);
    ThreadRepository::factory()->for($hidden)->withPullRequest(42)->create(['repo' => 'acme/api', 'pull_request_url' => 'https://github.com/acme/api/pull/42', 'pull_request_head_sha' => 'fed456abc']);

    expect((string) askOutsideMerge($thread, $priya, ['number' => 42])->content())->toContain('on its current commit')->not->toContain('fed456a')
        ->and(ArmedMerge::query()->sole()->thread_repository_id)->toBeNull();
});

it('ends every waiting merge when somebody cancels in the thread of the pull request', function (bool $isByTool) {
    [$thread, $priya] = outsideMergeWorld();
    $row = ThreadRepository::query()->where('thread_id', $thread->id)->sole();
    app(ArmedMerges::class)->arm($thread, $row, $priya, 'abc123def', 'squash', 'menu');
    app(ArmedMerges::class)->arm(Thread::factory()->create(), $row, User::factory()->create(), 'abc123def', 'squash', 'thread');
    $unlinked = app(ArmedMerges::class)->arm(Thread::factory()->create(), ArmedMerge::rowWithoutThread('acme/api', 598), User::factory()->create(), null, 'squash', 'thread');
    expect(ArmedMerge::query()->open()->count())->toBe(3);

    $isByTool
        ? askOutsideMerge($thread, $priya, ['cancel' => true])
        : $this->actingAs($priya)->deleteJson(route('threads.pull-requests.armed-merge.destroy', ['thread' => $thread, 'row' => $row->id]))->assertOk();

    expect(ArmedMerge::query()->open()->count())->toBe(0)
        ->and($unlinked->refresh()->resolved_by_user_id)->toBeNull();
})->with(['from the menu' => false, 'by asking' => true]);

it('keeps the choice for the thread when somebody outside it asks for the merge later', function () {
    [$thread, $priya] = outsideMergeWorld();
    $row = ThreadRepository::query()->where('thread_id', $thread->id)->sole();
    app(ArmedMerges::class)->arm($thread, $row, $priya, 'abc123def', 'squash', 'menu', keepsOpen: true);
    app(ArmedMerges::class)->arm(Thread::factory()->create(), $row, User::factory()->create(), 'abc123def', 'squash', 'thread');

    app(ThreadPullRequestSync::class)->recordOutcome($row->refresh(), true);

    expect($row->refresh()->only('merge_keeps_open', 'merged_by_user_id'))->toBe(['merge_keeps_open' => true, 'merged_by_user_id' => $priya->id]);
});

it('waits for the review that a hidden thread works on', function () {
    [$thread, $priya] = outsideMergeWorld();
    $hidden = Thread::factory()->create(['repo' => 'acme/api', 'visibility' => 'private', 'owner_user_id' => User::factory()->create()->id]);
    $row = ThreadRepository::factory()->for($hidden)->withPullRequest(42)->create(['repo' => 'acme/api', 'pull_request_url' => 'https://github.com/acme/api/pull/42', 'pull_request_head_sha' => 'fed456abc']);
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);
    addressFinding(addressReview(42, ['commit_sha_reviewed' => 'fed456abc'], 'acme/api'), 'must_fix');
    askOutsideMerge($thread, $priya, ['number' => 42]);
    ReviewAddressRound::factory()->create(['thread_id' => $hidden->id, 'repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => $row->pull_request_url, 'state' => 'done']);
    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/graphql' => Http::response(outsideMergeAnswer())]);

    expect(checkOutsideMerge()->only('state', 'waits_for_review'))->toBe(['state' => 'armed', 'waits_for_review' => true]);
    Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'PUT');
});

it('neither replaces nor takes over the merge of somebody who cannot see the thread', function () {
    [$thread, $priya] = outsideMergeWorld();
    $row = ThreadRepository::query()->where('thread_id', $thread->id)->sole();
    $theirs = app(ArmedMerges::class)->arm(Thread::factory()->create(), ArmedMerge::rowWithoutThread('acme/api', 598), User::factory()->create(), null, 'squash', 'thread');
    $this->actingAs($priya)->postJson(route('threads.pull-requests.armed-merge.address', ['thread' => $thread, 'row' => $row->id]))->assertNotFound();

    app(ArmedMerges::class)->arm($thread, $row, $priya, 'abc123def', 'squash', 'menu');

    expect($theirs->refresh()->state)->toBe('armed');
});

it('still replaces and cancels the merge a person asked for before a thread held the pull request', function () {
    [$thread, $priya] = outsideMergeWorld();
    askOutsideMerge($thread, $priya, ['number' => 42]);
    $early = ArmedMerge::query()->sole();
    ThreadRepository::factory()->for(Thread::factory()->create(['repo' => 'acme/api']))->withPullRequest(42)->create(['repo' => 'acme/api', 'pull_request_url' => 'https://github.com/acme/api/pull/42', 'pull_request_head_sha' => 'fed456abc']);

    expect(askOutsideMerge($thread, $priya, ['number' => 42, 'cancel' => true])->isError())->toBeFalse()
        ->and($early->refresh()->state)->toBe('cancelled');

    $early->update(['state' => 'armed']);
    askOutsideMerge($thread, $priya, ['number' => 42]);

    expect($early->refresh()->reason)->toBe('replaced')
        ->and(ArmedMerge::query()->open()->count())->toBe(1);
});

it('merges from a thread with public repo limits only in its own repo and in public ones', function (string $repo, ?GitHubVisibility $visibility, bool $isAllowed) {
    [$thread, $priya] = outsideMergeWorld();
    // The model keeps the limits a thread started with.
    Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->toBase()->update(['has_public_repo_limits' => true]);
    $thread->refresh();
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'github_visibility' => $visibility]);

    expect(askOutsideMerge($thread, $priya, ['repo' => $repo, 'number' => 42])->isError())->toBe(! $isAllowed)
        ->and(ArmedMerge::query()->count())->toBe($isAllowed ? 1 : 0);
})->with([
    'its own repo' => ['acme/api', null, true],
    'a public repo' => ['acme/web', GitHubVisibility::Public, true],
    'a private repo' => ['acme/web', GitHubVisibility::Private, false],
    'a repo of unknown visibility' => ['acme/web', null, false],
    'a repo Yak does not know' => ['acme/other', null, false],
]);

it('takes a number without a repository as the pull request of the thread, in whichever repository it is', function () {
    [$thread, $priya] = outsideMergeWorld();
    $second = ThreadRepository::factory()->for($thread)->withPullRequest(42)->create(['repo' => 'acme/web', 'role' => 'changes', 'pull_request_head_sha' => 'fed456abc']);

    askOutsideMerge($thread, $priya, ['number' => 42]);
    expect(ArmedMerge::query()->sole()->thread_repository_id)->toBe($second->id);

    ThreadRepository::query()->where('repo', 'acme/api')->update(['pull_request_number' => 42]);
    expect((string) askOutsideMerge($thread, $priya, ['number' => 42])->content())->toContain('Pass repo with one of: acme/api, acme/web')
        ->and(ArmedMerge::query()->count())->toBe(1);
});

it('finds the thread that holds the pull request after the repository was renamed', function () {
    [$thread, $priya] = outsideMergeWorld();
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/website']);
    $row = ThreadRepository::factory()->for(Thread::factory()->create(['repo' => 'acme/web']))->withPullRequest(42)->create(['repo' => 'acme/web', 'pull_request_url' => 'https://github.com/acme/web/pull/42', 'pull_request_head_sha' => 'fed456abc']);

    askOutsideMerge($thread, $priya, ['repo' => 'acme/website', 'number' => 42]);

    expect(ArmedMerge::query()->sole()->thread_repository_id)->toBe($row->id);
});

it('leaves the merge of somebody else alone when a person asks for the same pull request in the same thread', function () {
    [$thread, $priya] = outsideMergeWorld();
    $theirs = app(ArmedMerges::class)->arm($thread, ArmedMerge::rowWithoutThread('acme/web', 42), User::factory()->create(), null, 'squash', 'thread');

    askOutsideMerge($thread, $priya, ['repo' => 'acme/web', 'number' => 42]);

    expect($theirs->refresh()->state)->toBe('armed')
        ->and(ArmedMerge::query()->open()->count())->toBe(2);

    $theirs->update(['state' => 'paused', 'reason' => 'comment']);
    $this->actingAs($priya)->postJson(route('threads.armed-merges.again', ['thread' => $thread, 'armedMerge' => $theirs->id]), ['head_sha' => 'fed456abc'])->assertCreated();
    expect($theirs->refresh()->reason)->toBe('replaced')
        ->and(ArmedMerge::query()->open()->sole()->user_id)->toBe($priya->id);
});

it('ends a stopped merge of a pull request without a thread when GitHub says it was merged', function () {
    [$thread] = outsideMergeWorld();
    $armed = ArmedMerge::factory()->paused()->create(['thread_id' => $thread->id, 'thread_repository_id' => null, 'repo' => 'acme/web', 'pull_request_number' => 42]);
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]', 'installation_id' => 0]);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake();
    $payload = ['action' => 'closed', 'pull_request' => ['number' => 42, 'merged' => true, 'html_url' => 'https://github.com/acme/web/pull/42'], 'repository' => ['full_name' => 'acme/web']];

    $this->postJson('/webhooks/github', $payload, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'), 'X-GitHub-Event' => 'pull_request'])->assertOk();

    expect($armed->refresh()->only('state', 'reason'))->toBe(['state' => 'cancelled', 'reason' => 'merged_elsewhere']);
});

it('does not call a pull request of another thread closed when GitHub hides it from the person', function () {
    [$thread, $priya] = outsideMergeWorld();
    ThreadRepository::factory()->for(Thread::factory()->create(['repo' => 'acme/web']))->withPullRequest(42)->create(['repo' => 'acme/web', 'pull_request_head_sha' => 'fed456abc']);
    askOutsideMerge($thread, $priya, ['repo' => 'acme/web', 'number' => 42]);
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['repository' => null], 'errors' => [['type' => 'NOT_FOUND', 'message' => 'Could not resolve']]])]);

    $armed = checkOutsideMerge();

    expect($armed->thread_repository_id)->not->toBeNull()
        ->and($armed->only('state', 'reason'))->toBe(['state' => 'failed', 'reason' => 'refused'])
        ->and($armed->detail['message'])->toContain('GitHub does not show acme/web#42 to Priya Nair');
});

it('stops with the reason when GitHub refuses the repository, and tries again after any other failure', function (string $type, string $state) {
    [$thread, $priya] = outsideMergeWorld();
    askOutsideMerge($thread, $priya, ['repo' => 'acme/web', 'number' => 42]);
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['repository' => null], 'errors' => [['type' => $type, 'message' => 'Resource not accessible by integration']]])]);

    $armed = checkOutsideMerge();

    expect($armed->state)->toBe($state)
        ->and($armed->detail['message'] ?? null)->toBe($state === 'failed' ? 'Resource not accessible by integration' : null);
})->with(['refused' => ['FORBIDDEN', 'failed'], 'a rate limit' => ['RATE_LIMITED', 'armed']]);

it('shows the text of a comment only when every reader of the thread may read it', function (string $repo, ?GitHubVisibility $visibility, string $excerpt) {
    [$thread, $priya] = outsideMergeWorld();
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'github_visibility' => $visibility]);
    askOutsideMerge($thread, $priya, ['repo' => $repo, 'number' => 42]);
    $comment = ['createdAt' => now()->addMinute()->toIso8601ZuluString(), 'url' => null, 'bodyText' => 'The secret price', 'author' => ['login' => 'sam']];
    Http::fake(['api.github.com/graphql' => Http::response(outsideMergeAnswer(['comments' => ['nodes' => [$comment]]]))]);

    $armed = checkOutsideMerge();

    expect($armed->state)->toBe('paused')
        ->and($armed->detail)->toMatchArray(['author' => 'sam', 'excerpt' => $excerpt]);
})->with([
    'the repo of the thread' => ['acme/api', null, 'The secret price'],
    'a public repo' => ['acme/web', GitHubVisibility::Public, 'The secret price'],
    'a private repo' => ['acme/web', GitHubVisibility::Private, ''],
]);

it('goes on with the merge when the thread that holds the pull request is deleted', function () {
    [$thread, $priya] = outsideMergeWorld();
    $holder = Thread::factory()->create(['repo' => 'acme/web']);
    ThreadRepository::factory()->for($holder)->withPullRequest(42)->create(['repo' => 'acme/web', 'pull_request_head_sha' => 'fed456abc']);
    askOutsideMerge($thread, $priya, ['repo' => 'acme/web', 'number' => 42]);
    $holder->forceDelete();
    Http::fake(['api.github.com/graphql' => Http::response(outsideMergeAnswer()), 'api.github.com/repos/acme/web/pulls/42/merge' => Http::response(['merged' => true])]);

    expect(ArmedMerge::query()->sole()->thread_repository_id)->toBeNull()
        ->and(checkOutsideMerge()->state)->toBe('merged');
});

it('counts a comment from between the request and the first check, which pins the commit', function () {
    [$thread, $priya] = outsideMergeWorld();
    askOutsideMerge($thread, $priya, ['repo' => 'acme/web', 'number' => 42]);
    $comment = ['createdAt' => now()->addMinute()->toIso8601ZuluString(), 'url' => null, 'bodyText' => 'Wait', 'author' => ['login' => 'sam']];
    Http::fake(['api.github.com/graphql' => Http::response(outsideMergeAnswer(['comments' => ['nodes' => [$comment]]]))]);
    $this->travel(2)->minutes();

    expect(checkOutsideMerge()->only('state', 'reason'))->toBe(['state' => 'paused', 'reason' => 'comment']);
});

it('does not cancel the merge that somebody asked for in the thread that holds the pull request', function () {
    [$thread, $priya] = outsideMergeWorld();
    $other = Thread::factory()->create(['repo' => 'acme/api']);
    $row = ThreadRepository::factory()->for($other)->withPullRequest(42)->create(['repo' => 'acme/api', 'pull_request_url' => 'https://github.com/acme/api/pull/42', 'pull_request_head_sha' => 'fed456abc']);
    $theirs = app(ArmedMerges::class)->arm($other, $row, User::factory()->create(), 'fed456abc', 'squash', 'menu');

    expect(askOutsideMerge($thread, $priya, ['number' => 42, 'cancel' => true])->isError())->toBeTrue()
        ->and($theirs->refresh()->state)->toBe('armed');
});

it('tells a person who may only read the repository when the pull request is ready', function () {
    [$thread, $priya] = outsideMergeWorld();
    $row = ThreadRepository::query()->where('thread_id', $thread->id)->sole();
    app(ArmedMerges::class)->arm($thread, $row, $priya, 'fed456abc', null, 'menu', tellsOnly: true);
    Http::fake(['api.github.com/graphql' => Http::response(outsideMergeAnswer(permission: 'READ'))]);

    expect(checkOutsideMerge()->only('state', 'reason'))->toBe(['state' => 'cancelled', 'reason' => 'ready']);
});

it('still waits for the push when the row of the pull request is deleted', function () {
    [$thread, $priya] = outsideMergeWorld();
    askOutsideMerge($thread, $priya, ['after_push' => true]);
    ThreadRepository::query()->where('thread_id', $thread->id)->sole()->delete();
    Http::fake(['api.github.com/graphql' => Http::response(outsideMergeAnswer(['headRefOid' => 'abc123def']))]);

    expect(checkOutsideMerge()->only('thread_repository_id', 'state', 'head_sha'))->toBe(['thread_repository_id' => null, 'state' => 'armed', 'head_sha' => null]);
});

it('still finds the merge a person asked for after the thread of the pull request became private', function () {
    [$thread, $priya] = outsideMergeWorld();
    $holder = Thread::factory()->create(['repo' => 'acme/api']);
    ThreadRepository::factory()->for($holder)->withPullRequest(42)->create(['repo' => 'acme/api', 'pull_request_url' => 'https://github.com/acme/api/pull/42', 'pull_request_head_sha' => 'fed456abc']);
    askOutsideMerge($thread, $priya, ['number' => 42]);
    $early = ArmedMerge::query()->sole();
    expect($early->thread_repository_id)->not->toBeNull();
    $holder->forceFill(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])->save();

    askOutsideMerge($thread, $priya, ['number' => 42]);
    expect($early->refresh()->reason)->toBe('replaced');
    $early->update(['state' => 'armed']);

    expect(askOutsideMerge($thread, $priya, ['number' => 42, 'cancel' => true])->isError())->toBeFalse()
        ->and(ArmedMerge::query()->open()->count())->toBe(0);
});

it('leaves the merge of another thread that holds the same pull request alone when somebody arms one', function () {
    [$thread, $priya] = outsideMergeWorld();
    $other = Thread::factory()->create(['repo' => 'acme/api']);
    $theirRow = ThreadRepository::factory()->for($other)->withPullRequest(598)->create(['repo' => 'acme/api', 'pull_request_head_sha' => 'abc123def']);
    $theirs = app(ArmedMerges::class)->arm($other, $theirRow, User::factory()->create(), 'abc123def', 'squash', 'menu');

    askOutsideMerge($thread, $priya, []);

    expect($theirs->refresh()->state)->toBe('armed');
});

it('addresses what stopped the merge of the thread, also when somebody outside it asked later', function () {
    [$thread, $priya] = outsideMergeWorld();
    $row = ThreadRepository::query()->where('thread_id', $thread->id)->sole();
    $own = app(ArmedMerges::class)->arm($thread, $row, $priya, 'abc123def', 'squash', 'menu');
    $own->update(['state' => 'paused', 'reason' => 'comment', 'detail' => ['author' => 'sam']]);
    $outside = app(ArmedMerges::class)->arm(Thread::factory()->create(), $row, User::factory()->create(), 'abc123def', 'rebase', 'thread');
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturn(new ThreadMessageResult('sent', 'uuid-1', null));

    expect(app(ArmedMerges::class)->openFor([$row->id])->get($row->id)?->id)->toBe($own->id);
    $this->actingAs($priya)->postJson(route('threads.pull-requests.armed-merge.address', ['thread' => $thread, 'row' => $row->id]))
        ->assertCreated()->assertJsonPath('method', 'squash');

    expect($own->refresh()->reason)->toBe('replaced')
        ->and($outside->refresh()->state)->toBe('armed');
});

it('cancels also the merge linked to another thread that holds the same pull request', function () {
    [$thread, $priya] = outsideMergeWorld();
    $other = Thread::factory()->create(['repo' => 'acme/api']);
    $theirRow = ThreadRepository::factory()->for($other)->withPullRequest(598)->create(['repo' => 'acme/api', 'pull_request_head_sha' => 'abc123def']);
    $theirs = app(ArmedMerges::class)->arm($other, $theirRow, User::factory()->create(), 'abc123def', 'squash', 'menu');

    expect(askOutsideMerge($thread, $priya, ['cancel' => true])->isError())->toBeFalse()
        ->and($theirs->refresh()->only('state', 'resolved_by_user_id'))->toBe(['state' => 'cancelled', 'resolved_by_user_id' => null]);
});

it('does not call a merge failed when another one of the same pull request merges at that moment', function () {
    [$thread, $priya] = outsideMergeWorld();
    $second = app(ArmedMerges::class)->arm(Thread::factory()->create(), ArmedMerge::rowWithoutThread('acme/web', 42), $priya, 'fed456abc', 'squash', 'thread');
    $sam = User::factory()->create(['github_id' => 78, 'github_login' => 'sam', 'github_access_token' => 'ghu_sam', 'github_linked_at' => now()]);
    $first = app(ArmedMerges::class)->arm($thread, ArmedMerge::rowWithoutThread('acme/web', 42), $sam, 'fed456abc', 'squash', 'thread');
    $check = fn (ArmedMerge $armed) => app()->call([new CheckArmedMergeJob($armed->id), 'handle']);
    $merges = 0;
    $isMerged = false;
    Http::fake([
        'api.github.com/graphql' => function () use (&$isMerged) {
            return Http::response(outsideMergeAnswer(['state' => $isMerged ? 'MERGED' : 'OPEN']));
        },
        'api.github.com/repos/acme/web/pulls/42/merge' => function () use (&$merges, &$isMerged, $check, $second) {
            if (++$merges > 1) {
                return Http::response(['message' => 'Pull Request is not mergeable'], 405);
            }

            $check($second);
            $isMerged = true;

            return Http::response(['merged' => true]);
        },
    ]);

    $check($first);
    expect($first->refresh()->state)->toBe('merged')
        ->and($second->refresh()->state)->toBe('armed');

    $check($second);
    expect($second->refresh()->only('state', 'reason'))->toBe(['state' => 'cancelled', 'reason' => 'merged_elsewhere']);
});

it('leaves the choice saved on the row alone when somebody outside the thread asks for the merge', function () {
    [$thread, $priya] = outsideMergeWorld();
    $row = ThreadRepository::query()->where('thread_id', $thread->id)->sole();
    $row->forceFill(['merge_keeps_open' => true, 'merged_by_user_id' => $priya->id])->save();

    app(ArmedMerges::class)->arm(Thread::factory()->create(), $row, User::factory()->create(), 'abc123def', 'squash', 'thread');

    expect($row->refresh()->only('merge_keeps_open', 'merged_by_user_id'))->toBe(['merge_keeps_open' => true, 'merged_by_user_id' => $priya->id]);
});

it('replaces the merge that somebody else asked for in the thread of the pull request', function () {
    [$thread, $priya] = outsideMergeWorld();
    $row = ThreadRepository::query()->where('thread_id', $thread->id)->sole();
    $theirs = app(ArmedMerges::class)->arm($thread, $row, User::factory()->create(), 'abc123def', 'squash', 'menu');

    askOutsideMerge($thread, $priya, []);

    expect($theirs->refresh()->reason)->toBe('replaced')
        ->and(ArmedMerge::query()->open()->sole()->user_id)->toBe($priya->id);
});

it('ends a merge of an older release when nothing names its pull request any more', function () {
    ArmedMerge::factory()->create(['thread_repository_id' => null]);

    expect(checkOutsideMerge()->state)->toBe('cancelled');
});
