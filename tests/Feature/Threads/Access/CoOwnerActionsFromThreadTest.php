<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\RepositoryPermission;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Threads\AnswerThreadEarlyWarningJob;
use App\Jobs\Threads\ApplyThreadCoOwnerDecisionJob;
use App\Models\ActionRun;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
    configureFakeGitHubApp();
    config()->set('yak.pr_title_writer.enabled', false);
    Bus::fake([SendCoOwnerMessagesJob::class, SendNotificationJob::class, RunFollowUpJob::class]);
    $this->repository = Repository::factory()->create(['slug' => 'o-r', 'github_full_name' => 'o/r', 'default_branch' => 'main']);
    $this->requester = User::factory()->create(['name' => 'Rita Requester']);
    $this->coOwner = User::factory()->withGitHub()->create(['name' => 'Alex Morgan']);
    $this->task = YakTask::factory()->awaitingCoOwner()->create(['repo' => 'o-r', 'branch_name' => 'yak/x', 'source' => 'slack', 'description' => 'Fix auth', 'started_by_user_id' => $this->requester->id]);
    $this->thread = Thread::query()->findOrFail($this->task->thread_id);
    $this->request = CoOwnerRequest::factory()->create(['task_id' => $this->task->id, 'repository_id' => $this->repository->id, 'asked_user_ids' => [$this->coOwner->id]]);

    // A test changes what GitHub answers through these two.
    $this->role = 'write';
    $this->pulls = Http::sequence()->whenEmpty(Http::response(['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7']));

    Http::fake(gitHubTokenFake() + [
        'api.github.com/user/4242' => Http::response(['login' => 'amorgan']),
        'api.github.com/user/9*' => Http::response(['login' => 'viewer']),
        'api.github.com/repos/o/r/pulls/7' => Http::response([]),
        'api.github.com/repos/o/r/assignees/*' => Http::response([], 204),
        'api.github.com/repos/o/r/issues/7/assignees' => Http::response([]),
        'api.github.com/app' => Http::response(['slug' => 'yak']),
        'api.github.com/repos/o/r/collaborators/*/permission' => fn () => Http::response(['role_name' => $this->role]),
        'api.github.com/repos/o/r/pulls?*' => Http::response([]),
        'api.github.com/repos/o/r/pulls' => $this->pulls,
        'api.github.com/repos/o/r/issues/*/labels' => Http::response([]),
        'api.github.com/repos/o/r/pulls/*/requested_reviewers' => Http::response([]),
        'api.github.com/repos/o/r/git/refs/*' => Http::response([], 204),
        'api.github.com/graphql' => Http::response(['data' => []]),
        'api.github.com/repos/o/r/compare/*' => Http::response([]),
    ]);
});

/** The run the last action left on the thread: the queue is synchronous in tests, so the job has finished. */
function coOwnerActionRun(string $kind): ActionRun
{
    return ActionRun::query()->where('kind', 'like', "{$kind}:%")->latest('id')->firstOrFail();
}

/** @return array<string, string> the verb of each co-owner route and its method */
function coOwnerThreadRoutes(): array
{
    return ['approve' => 'post', 'request-changes' => 'post', 'reject' => 'post', 'withdraw' => 'post', 'check-access' => 'post', 'tag' => 'post', 'decline' => 'post', 'candidates' => 'get'];
}

it('keeps the approval when GitHub does not answer and opens the pull request on the next try', function () {
    $this->pulls->push(['message' => 'ghs_secret_token'], 503);

    $this->actingAs($this->coOwner)->post(route('threads.co-owner.approve', $this->thread))
        ->assertRedirect(route('threads.show', $this->thread));

    $failed = coOwnerActionRun('co-owner.approve');
    expect($failed)->status->toBe('failed')->result->toMatchArray(['keepsApproval' => true])
        ->and($failed->message)->not->toContain('ghs_secret_token')
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Approved);

    $this->actingAs($this->coOwner)->post(route('threads.co-owner.approve', $this->thread))->assertRedirect();

    expect(coOwnerActionRun('co-owner.approve'))->status->toBe('done')->result->toBe(['sentence' => 'Approved. PR #7 is open.'])
        ->and($this->task->fresh()->pr_url)->toBe('https://github.com/o/r/pull/7');
});

it('puts the approval back and keeps the words of GitHub off the page when GitHub refuses the pull request', function () {
    $this->pulls->push(['message' => 'ghs_secret_token is invalid'], 422);

    $this->actingAs($this->coOwner)->post(route('threads.co-owner.approve', $this->thread))->assertRedirect();

    $run = coOwnerActionRun('co-owner.approve');
    expect($run)->status->toBe('failed')
        ->and($run->message)->not->toContain('ghs_secret_token')
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
});

it('checks write access again in the job, so a person who may only read neither approves nor rejects', function () {
    RemoteRead::put("co-owner-write-access:{$this->repository->id}:4242", 'write');
    $this->role = 'read';

    foreach (['approve', 'reject'] as $verb) {
        $this->actingAs($this->coOwner)->post(route("threads.co-owner.{$verb}", $this->thread))
            ->assertRedirect(route('threads.show', $this->thread));

        expect(coOwnerActionRun("co-owner.{$verb}"))->status->toBe('failed')->result->toMatchArray(['reason' => 'no_write_access'])
            ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
    }
});

it('requires feedback to request changes and sends it as a follow-up', function () {
    $this->actingAs($this->coOwner)->post(route('threads.co-owner.request-changes', $this->thread), ['feedback' => ''])->assertSessionHasErrors('feedback');
    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);

    $this->actingAs($this->coOwner)->post(route('threads.co-owner.request-changes', $this->thread), ['feedback' => 'Use the existing guard.'])->assertRedirect();

    expect(coOwnerActionRun('co-owner.request-changes')->result)->toBe(['sentence' => 'Feedback sent. Yak is running a follow-up.'])
        ->and($this->request->fresh()->only('status', 'feedback'))->toBe(['status' => CoOwnerRequestStatus::ChangesRequested, 'feedback' => 'Use the existing guard.']);
});

it('rejects the task that holds the request, not a later one, and a late approval finds it resolved', function () {
    $head = YakTask::factory()->create(['thread_id' => $this->thread->id, 'parent_task_id' => $this->task->id, 'repo' => 'o-r']);
    $headStatus = $head->fresh()->status;

    $this->actingAs($this->coOwner)->post(route('threads.co-owner.reject', $this->thread))->assertRedirect();

    expect(coOwnerActionRun('co-owner.reject'))->status->toBe('done')->result->toBe(['sentence' => 'Rejected. The branch was deleted.'])
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Rejected)
        ->and($head->fresh()->status)->toBe($headStatus)
        ->and($this->task->fresh()->status)->not->toBe($headStatus);

    $this->actingAs($this->coOwner)->post(route('threads.co-owner.approve', $this->thread))->assertRedirect();

    expect(coOwnerActionRun('co-owner.approve'))->status->toBe('failed')->result->toMatchArray(['reason' => 'already_resolved']);
});

it('lets only the requester withdraw', function () {
    $this->actingAs($this->coOwner)->post(route('threads.co-owner.withdraw', $this->thread))->assertRedirect();
    expect(coOwnerActionRun('co-owner.withdraw')->result)->toMatchArray(['reason' => 'not_requester'])
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);

    $this->actingAs($this->requester)->post(route('threads.co-owner.withdraw', $this->thread))->assertRedirect();
    expect(coOwnerActionRun('co-owner.withdraw')->result)->toBe(['sentence' => 'Withdrawn. The branch was deleted.'])
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Withdrawn);
});

it('forgets the cached write access on check again', function () {
    $key = "co-owner-write-access:{$this->repository->id}:4242";
    RemoteRead::put($key, 'read');

    $this->actingAs($this->coOwner)->post(route('threads.co-owner.check-access', $this->thread))->assertRedirect(route('threads.show', $this->thread));

    expect(RemoteRead::peek($key, 600))->toBeNull();
});

it('says there is nothing to decide in a thread without a co-owner request', function () {
    $thread = Thread::factory()->create(['repo' => 'o-r']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'o-r']);
    $this->actingAs($this->coOwner);

    foreach (['approve', 'request-changes', 'reject', 'withdraw', 'check-access'] as $verb) {
        $this->postJson(route("threads.co-owner.{$verb}", $thread), ['feedback' => 'x'])->assertStatus(422)->assertJsonValidationErrors('thread');
        $this->post(route("threads.co-owner.{$verb}", $thread), ['feedback' => 'x'])->assertSessionHas('error', 'This thread has nothing to decide.');
    }
});

it('takes no decision and no early warning answer in a closed thread', function () {
    $this->thread->update(['status' => 'closed', 'closed_at' => now(), 'close_reason' => 'merged']);
    RemoteRead::put($key = "co-owner-write-access:{$this->repository->id}:4242", 'read');
    $this->actingAs($this->coOwner);

    foreach (array_keys(array_filter(coOwnerThreadRoutes(), fn (string $method): bool => $method === 'post')) as $verb) {
        $this->post(route("threads.co-owner.{$verb}", $this->thread), ['feedback' => 'x', 'user_id' => $this->coOwner->id])
            ->assertSessionHas('error', 'This thread is closed.');
        session()->forget('error');
    }

    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and(ActionRun::query()->count())->toBe(0)
        ->and(RemoteRead::peek($key, 600))->not->toBeNull();
});

/** Every co-owner route answers this person exactly as it answers for a thread that does not exist. */
function assertCoOwnerRoutesHide(Thread $thread, User $person): void
{
    config()->set('app.debug', false);

    foreach (coOwnerThreadRoutes() as $verb => $method) {
        $payload = ['feedback' => 'x', 'user_id' => $person->id];
        $hidden = test()->actingAs($person)->{$method}(route("threads.co-owner.{$verb}", $thread), $payload);
        $missing = test()->actingAs($person)->{$method}(route("threads.co-owner.{$verb}", 'missing-thread'), $payload);
        // The page of a missing thread repeats the address that was asked for, and nothing else differs. The list of
        // pull requests in the sidebar is left out: it is read in the background and may have arrived in between.
        $body = fn (TestResponse $response): string => (string) preg_replace('/"unthreadedPullRequests":\{[^}]*\}/', '', str_replace($thread->public_id, 'missing-thread', (string) $response->getContent()));

        expect([$verb, $hidden->status(), $body($hidden)])->toBe([$verb, 404, $body($missing)]);
    }

    expect(ActionRun::query()->count())->toBe(0);
}

it('hides every co-owner route of a team thread from a person who cannot open its repository', function () {
    askGitHubWhoOpensRepositories();
    letOpen($this->repository, RepositoryPermission::Write, $this->requester, $this->coOwner);

    assertCoOwnerRoutesHide($this->thread, User::factory()->create());

    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
});

it('hides every co-owner route of a private thread from a stranger and lets a person it is shared with reach them', function () {
    [$stranger, $viewer] = User::factory()->count(2)->create()->all();
    $this->thread->forceFill(['visibility' => 'private', 'owner_user_id' => $this->requester->id])->save();
    ThreadShare::query()->create(['thread_id' => $this->thread->id, 'user_id' => $viewer->id]);

    assertCoOwnerRoutesHide($this->thread, $stranger);

    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);

    foreach (coOwnerThreadRoutes() as $verb => $method) {
        assertReachesTheAction($this->actingAs($viewer)->{$method}(route("threads.co-owner.{$verb}", $this->thread), ['feedback' => 'x', 'user_id' => $this->coOwner->id]));
    }
});

it('queues one approval for two clicks and calls nothing outside while the request runs', function () {
    Queue::fake();
    Http::preventStrayRequests();

    $this->actingAs($this->coOwner)->post(route('threads.co-owner.approve', $this->thread))->assertRedirect();
    $this->actingAs($this->coOwner)->post(route('threads.co-owner.approve', $this->thread));

    Queue::assertPushed(ApplyThreadCoOwnerDecisionJob::class, 1);
    Http::assertNothingSent();
    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and(coOwnerActionRun('co-owner.approve')->status)->toBe('pending');
});

it('shows the access of the viewer as checking until the background read has found it', function () {
    Queue::fake();
    $page = fn () => $this->actingAs($this->coOwner)->get("/threads/{$this->thread->public_id}");

    $page()->assertInertia(fn (Assert $props) => $props->where('coOwner.viewer.access', 'checking'));
    Http::assertNothingSent();

    Queue::pushed(RefreshRemoteReadJob::class)->each(fn (RefreshRemoteReadJob $job) => app()->call([$job, 'handle']));

    $page()->assertInertia(fn (Assert $props) => $props->where('coOwner.viewer.access', 'write'));
});

describe('early warning', function () {
    beforeEach(function () {
        $this->warned = YakTask::factory()->create(['repo' => 'o-r', 'started_by_user_id' => $this->requester->id, 'early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown']]);
        $this->warnedThread = Thread::query()->findOrFail($this->warned->thread_id);
        $this->writer = User::factory()->withGitHub(1, 'a')->create(['name' => 'Wanda Writer']);
        RemoteRead::put("co-owner-write-access:{$this->repository->id}:1", 'write');
    });

    it('lets only the requester tag a co-owner', function () {
        $this->actingAs($this->writer)->post(route('threads.co-owner.tag', $this->warnedThread), ['user_id' => $this->writer->id])->assertRedirect();

        expect(coOwnerActionRun('early-warning.tag'))->status->toBe('failed')
            ->and($this->warned->fresh()->tagged_co_owner_user_id)->toBeNull();

        $this->actingAs($this->requester)->post(route('threads.co-owner.tag', $this->warnedThread), ['user_id' => $this->writer->id])
            ->assertRedirect(route('threads.show', $this->warnedThread));

        expect(coOwnerActionRun('early-warning.tag'))->status->toBe('done')
            ->and($this->warned->fresh())->tagged_co_owner_user_id->toBe($this->writer->id)->early_warning->toMatchArray(['state' => 'tagged']);
    });

    it('lets only the requester decline', function () {
        $this->actingAs($this->writer)->post(route('threads.co-owner.decline', $this->warnedThread))->assertRedirect();
        expect(coOwnerActionRun('early-warning.decline'))->status->toBe('failed')
            ->and($this->warned->fresh()->early_warning['state'])->toBe('shown');

        $this->actingAs($this->requester)->post(route('threads.co-owner.decline', $this->warnedThread))->assertRedirect();
        expect(coOwnerActionRun('early-warning.decline'))->status->toBe('done')
            ->and($this->warned->fresh()->early_warning['state'])->toBe('declined');
    });

    it('lists the candidates for the requester, read in the background, and none for anyone else', function () {
        $candidates = fn (User $person) => $this->actingAs($person)->getJson(route('threads.co-owner.candidates', $this->warnedThread))->assertOk();

        $candidates($this->requester)->assertJsonPath('state', 'loading');
        $candidates($this->requester)->assertJsonPath('state', 'ready')->assertJsonFragment(['id' => $this->writer->id, 'name' => 'Wanda Writer']);

        $candidates($this->writer);
        $candidates($this->writer)->assertJsonPath('data', ['candidates' => [], 'isComplete' => true]);
    });

    it('says there is nothing to decide in a thread without a task', function () {
        $empty = Thread::factory()->create(['repo' => 'o-r']);

        $this->actingAs($this->requester)->postJson(route('threads.co-owner.decline', $empty))->assertStatus(422);
        $this->actingAs($this->requester)->getJson(route('threads.co-owner.candidates', $empty))->assertStatus(422);
    });

    it('queues the answer without calling GitHub or Slack', function () {
        Queue::fake();
        Http::preventStrayRequests();

        $this->actingAs($this->requester)->post(route('threads.co-owner.tag', $this->warnedThread), ['user_id' => $this->coOwner->id])->assertRedirect();

        Queue::assertPushed(AnswerThreadEarlyWarningJob::class, 1);
        Http::assertNothingSent();
        expect($this->warned->fresh()->tagged_co_owner_user_id)->toBeNull();
    });
});
