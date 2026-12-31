<?php

use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\ChangePullRequestJob;
use App\Jobs\Threads\MergeAllPullRequestsJob;
use App\Jobs\Threads\MergePullRequestJob;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/merging_helpers.php';

/** @return array<string, array{0: string, 1: string, 2: array<string, mixed>}> every pull request action of a row, as the page posts it */
function prRouteActions(Thread $thread, ThreadRepository $row): array
{
    $url = fn (string $name): string => route("threads.pull-requests.{$name}", ['thread' => $thread, 'row' => $row->id]);

    return [
        'merge' => ['postJson', $url('merge'), ['head_sha' => 'abc123def']],
        'merge all' => ['postJson', route('threads.pull-requests.merge-all', $thread), ['heads' => [$row->id => 'abc123def']]],
        'draft' => ['postJson', $url('draft'), []],
        'ready' => ['postJson', $url('ready'), []],
        'update branch' => ['postJson', $url('update-branch'), ['head_sha' => 'abc123def']],
        'request review' => ['postJson', $url('request-review'), ['reviewers' => ['ana']]],
    ];
}

/** Runs one of the small actions and gives the result of its run. */
function prRouteChange(Thread $thread, User $user, ThreadRepository $row, string $action, ?string $head = null, array $reviewers = [], array $removed = []): array
{
    $run = ActionRuns::start($thread, ChangePullRequestJob::kindFor($action, $row->id), $user);
    (new ChangePullRequestJob($run->id, $action, $user->id, $row->id, $head, $reviewers, $removed))->handle();

    return $run->refresh()->result;
}

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
});

it('hides a private thread from a stranger and refuses who cannot drive, on every action', function () {
    [$owner, $thread, $row] = prMergeWorld();
    $thread->forceFill(['visibility' => 'private'])->save();
    $paused = prMergeArmed($thread, $row, $owner, ['state' => 'paused', 'reason' => 'comment']);
    $outside = prMergeArmed($thread, null, $owner);
    $this->mock(ThreadMessageSender::class)->shouldNotReceive('send');
    $armedUrl = fn (string $name): string => route("threads.pull-requests.armed-merge.{$name}", ['thread' => $thread, 'row' => $row->id]);
    $outsideUrl = fn (string $name): string => route("threads.armed-merges.{$name}", ['thread' => $thread, 'armedMerge' => $outside->id]);
    $routes = [
        ...prRouteActions($thread, $row),
        'arm' => ['postJson', $armedUrl('store'), ['head_sha' => 'abc123def']],
        'cancel' => ['deleteJson', $armedUrl('destroy'), []],
        'address' => ['postJson', $armedUrl('address'), []],
        'cancel outside' => ['deleteJson', $outsideUrl('destroy'), []],
        'arm outside again' => ['postJson', $outsideUrl('again'), ['head_sha' => 'abc123def']],
    ];
    $statuses = function (User $user) use ($routes): array {
        $this->actingAs($user);

        return array_map(fn (array $route): int => $this->{$route[0]}($route[1], $route[2])->status(), $routes);
    };

    expect($statuses(prMergePerson()))->toBe(array_fill_keys(array_keys($routes), 404));

    // Everybody who sees a thread can drive it today, so the second right is taken away by hand.
    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());

    expect($statuses($owner))->toBe(array_fill_keys(array_keys($routes), 403))
        ->and($paused->refresh()->state)->toBe('paused')
        ->and($outside->refresh()->state)->toBe('armed')
        ->and(ArmedMerge::query()->count())->toBe(2);
    Queue::assertNothingPushed();
});

it('refuses input that names no commit, method or open pull request of the thread', function () {
    [$owner, $thread, $row] = prMergeWorld();
    $elsewhere = ThreadRepository::factory()->for(Thread::factory()->create(['owner_user_id' => $owner->id]))->withPullRequest(3)->create();
    $this->actingAs($owner);
    $merge = fn (ThreadRepository $target, array $payload): int => $this->postJson(route('threads.pull-requests.merge', ['thread' => $thread, 'row' => $target->id]), $payload)->status();
    $all = fn (array $heads): int => $this->postJson(route('threads.pull-requests.merge-all', $thread), ['heads' => $heads])->status();

    expect([
        'no head' => $merge($row, []),
        'an unknown method' => $merge($row, ['head_sha' => 'abc123def', 'method' => 'fast-forward']),
        'a row of another thread' => $merge($elsewhere, ['head_sha' => 'abc123def']),
        'merge all of an unknown row' => $all([$row->id + 1000 => 'abc123def']),
        'merge all with one unknown row' => $all([$row->id => 'abc123def', $elsewhere->id => 'bbb2222']),
    ])->toBe(['no head' => 422, 'an unknown method' => 422, 'a row of another thread' => 404, 'merge all of an unknown row' => 422, 'merge all with one unknown row' => 422]);

    foreach (['merged', 'closed'] as $state) {
        $row->forceFill(['pull_request_state' => $state])->save();

        expect($merge($row, ['head_sha' => 'abc123def']))->toBe(404, $state)
            ->and($this->postJson(route('threads.pull-requests.draft', ['thread' => $thread, 'row' => $row->id]))->status())->toBe(404, $state);
    }

    Queue::assertNothingPushed();
});

it('queues each action without a call to GitHub, and a second click joins the pending run', function () {
    [$owner, $thread, $row] = prMergeWorld();
    prMergeExtraRow($thread, 8, 'acme/web', 'bbb2222');
    $this->actingAs($owner);
    $ids = [];

    foreach (prRouteActions($thread, $row) as $name => [, $url, $payload]) {
        $payload += $name === 'merge' ? ['method' => 'merge', 'bypass' => true, 'force' => true, 'keep_open' => true] : [];
        $payload += $name === 'merge all' ? ['method' => 'merge', 'keep_open' => false] : [];
        $ids[$name] = $this->postJson($url, $payload)->assertStatus(202)->assertJsonPath('status', 'pending')->json('id');
    }

    [, $url, $payload] = prRouteActions($thread, $row)['merge'];

    expect($this->postJson($url, $payload)->json('id'))->toBe($ids['merge']);
    Queue::assertPushed(MergePullRequestJob::class, 1);
    Queue::assertPushed(MergePullRequestJob::class, fn (MergePullRequestJob $job): bool => [$job->rowId, $job->userId, $job->seenHeadSha, $job->method, $job->bypass, $job->force, $job->keepsOpen] === [$row->id, $owner->id, 'abc123def', 'merge', true, true, true]);
    Queue::assertPushed(MergeAllPullRequestsJob::class, fn (MergeAllPullRequestsJob $job): bool => [$job->threadId, $job->userId, $job->seenHeadShas, $job->method, $job->keepsOpen] === [$thread->id, $owner->id, [$row->id => 'abc123def'], 'merge', false]);
    expect(Queue::pushed(ChangePullRequestJob::class)->map(fn (ChangePullRequestJob $job): array => [$job->action, $job->expectedHeadSha, $job->reviewers])->all())
        ->toBe([['draft', null, []], ['ready', null, []], ['update-branch', 'abc123def', []], ['request-review', null, ['ana']]]);
});

it('leaves the choice for the thread out of the job when the person did not say', function () {
    [$owner, $thread, $row] = prMergeWorld();
    $actions = prRouteActions($thread, $row);

    foreach (['merge', 'merge all'] as $name) {
        $this->actingAs($owner)->postJson($actions[$name][1], $actions[$name][2])->assertStatus(202);
    }

    Queue::assertPushed(MergePullRequestJob::class, fn (MergePullRequestJob $job): bool => $job->keepsOpen === null);
    Queue::assertPushed(MergeAllPullRequestsJob::class, fn (MergeAllPullRequestsJob $job): bool => $job->keepsOpen === null);
});

it('merges as the teammate who clicked, never as the owner', function () {
    [, $thread, $row] = prMergeWorld();
    $second = prMergeExtraRow($thread, 8, 'acme/web', 'bbb2222');
    $teammate = prMergePerson(['github_access_token' => 'gho_teammate']);
    $this->actingAs($teammate);
    Http::fake(['api.github.com/graphql' => Http::sequence()->push(prMergeAnswer())->push(prMergeAnswer(['headRefOid' => 'bbb2222'])), 'api.github.com/repos/*' => Http::response(['merged' => true])]);

    $this->postJson(route('threads.pull-requests.merge', ['thread' => $thread, 'row' => $row->id]), ['head_sha' => 'abc123def'])->assertStatus(202);
    runPushedJobs(MergePullRequestJob::class);
    $this->postJson(route('threads.pull-requests.merge-all', $thread), ['heads' => [$second->id => 'bbb2222']])->assertStatus(202);
    runPushedJobs(MergeAllPullRequestsJob::class);

    expect([$row->refresh()->merged_by_user_id, $second->refresh()->merged_by_user_id])->toBe([$teammate->id, $teammate->id]);
    Http::assertSentCount(4);
    Http::assertNotSent(fn (Request $request): bool => ! $request->hasHeader('Authorization', 'Bearer gho_teammate'));
});

it('converts to draft and marks ready, and sends nothing when it is already so', function () {
    [$owner, $thread, $row] = prMergeWorld();
    Http::fake(['api.github.com/graphql' => Http::sequence()
        ->push(prMergeAnswer())->push(['data' => []])
        ->push(prMergeAnswer(['isDraft' => true]))->push(['data' => []])
        ->push(prMergeAnswer(['isDraft' => true]))]);

    foreach (['draft', 'ready', 'draft'] as $action) {
        expect(prRouteChange($thread, $owner, $row, $action))->toBe(['outcome' => 'done', 'reason' => null], $action);
    }

    expect(Http::recorded()->map(fn (array $pair): ?string => preg_match('/(convertPullRequestToDraft|markPullRequestReadyForReview)/', $pair[0]->body(), $found) === 1 ? $found[1] : null)->filter()->values()->all())
        ->toBe(['convertPullRequestToDraft', 'markPullRequestReadyForReview']);
});

it('updates the branch with the seen head, and reports a refusal and a missing token', function () {
    [$owner, $thread, $row] = prMergeWorld();
    Http::fake(['api.github.com/repos/acme/api/pulls/7/update-branch' => Http::sequence()
        ->push(['message' => 'Updating pull request branch.'], 202)
        ->push(['message' => 'merge conflict between base and head'], 422)]);

    expect(prRouteChange($thread, $owner, $row, 'update-branch', 'abc123def'))->toBe(['outcome' => 'done', 'reason' => null])
        ->and(prRouteChange($thread, $owner, $row, 'update-branch', 'abc123def'))->toBe(['outcome' => 'refused', 'reason' => 'merge conflict between base and head']);
    Http::assertSent(fn (Request $request): bool => $request['expected_head_sha'] === 'abc123def');

    $owner->forceFill(['github_access_token' => null])->save();

    expect(prRouteChange($thread, $owner, $row, 'draft'))->toBe(['outcome' => 'needs_token', 'reason' => null]);
    Http::assertSentCount(2);
});

it('asks the new reviewer before it takes the old request back, and keeps the reviewers after a refusal', function () {
    [$owner, $thread, $row] = prMergeWorld();
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $row->update(['pull_request_requested_reviewers' => ['ana']]);
    Http::fake(['api.github.com/repos/acme/api/pulls/7/requested_reviewers' => Http::sequence()
        ->push(['message' => 'Reviews may only be requested from collaborators.'], 422)
        ->push([], 201)
        ->push([], 200)]);

    expect(prRouteChange($thread, $owner, $row, 'request-review', reviewers: ['bob'], removed: ['ana']))->toBe(['outcome' => 'refused', 'reason' => 'Reviews may only be requested from collaborators.'])
        ->and($row->refresh()->pull_request_requested_reviewers)->toBe(['ana']);
    Http::assertSentCount(1);

    $this->actingAs($owner)->postJson(route('threads.pull-requests.request-review', [$thread, $row->id]), ['reviewers' => ['Bob'], 'removed' => ['ana']])->assertAccepted();
    // The refused run above is finished, so this click starts a run of its own.
    runPushedJobs(ChangePullRequestJob::class);

    expect(Http::recorded()->slice(1)->map(fn (array $pair): array => [$pair[0]->method(), $pair[0]['reviewers']])->values()->all())->toBe([['POST', ['Bob']], ['DELETE', ['ana']]])
        ->and($row->refresh()->pull_request_requested_reviewers)->toBe(['bob'])
        ->and($row->pull_request_review_requested_at)->not->toBeNull();
});

it('asks for a GitHub token before it arms or addresses a merge, but not to cancel one', function () {
    [$owner, $thread, $row] = prMergeWorld(user: ['github_access_token' => null]);
    $paused = prMergeArmed($thread, $row, $owner, ['state' => 'paused', 'reason' => 'comment']);
    $outside = prMergeArmed($thread, null, $owner);
    $this->mock(ThreadMessageSender::class)->shouldNotReceive('send');
    $this->actingAs($owner);
    $routes = ['thread' => $thread, 'row' => $row->id];
    $message = 'Connect your GitHub account first: Yak merges as you.';

    $this->postJson(route('threads.pull-requests.armed-merge.store', $routes), ['head_sha' => 'abc123def'])->assertStatus(422)->assertJsonPath('message', $message);
    $this->postJson(route('threads.pull-requests.armed-merge.address', $routes))->assertStatus(422)->assertJsonPath('message', $message);
    $this->postJson(route('threads.armed-merges.again', ['thread' => $thread, 'armedMerge' => $outside->id]), ['head_sha' => 'abc123def'])->assertStatus(422)->assertJsonPath('message', $message);

    expect(ArmedMerge::query()->count())->toBe(2)
        ->and($outside->refresh()->state)->toBe('armed');

    $this->deleteJson(route('threads.pull-requests.armed-merge.destroy', $routes))->assertOk();

    expect($paused->refresh()->state)->toBe('cancelled');
});

it('addresses only a stopped merge, and passes on why Yak cannot take the request', function () {
    [$owner, $thread, $row] = prMergeWorld();
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andThrow(ThreadActionRefused::because(ThreadActionRefused::NOTHING_TO_PUBLISH, 'Yak cannot take this now.'));
    $this->actingAs($owner);
    $address = fn () => $this->postJson(route('threads.pull-requests.armed-merge.address', ['thread' => $thread, 'row' => $row->id]));

    $address()->assertNotFound();
    $this->deleteJson(route('threads.pull-requests.armed-merge.destroy', ['thread' => $thread, 'row' => $row->id]))->assertNotFound();
    $armed = prMergeArmed($thread, $row, $owner);
    $address()->assertStatus(422)->assertJsonPath('message', 'This merge is not paused or held.');
    // A pull request of the thread is not one of the cards outside it.
    $this->deleteJson(route('threads.armed-merges.destroy', ['thread' => $thread, 'armedMerge' => $armed->id]))->assertNotFound();
    $armed->update(['state' => 'held', 'reason' => 'conflicts']);
    $address()->assertStatus(422)->assertJsonPath('message', 'Yak cannot take this now.');

    expect(ArmedMerge::query()->sole()->state)->toBe('held');
});
