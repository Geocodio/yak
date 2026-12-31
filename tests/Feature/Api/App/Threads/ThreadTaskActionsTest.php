<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\RepositoryPermission;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\RenderVideoJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\SetupYakJob;
use App\Jobs\Threads\AnswerThreadEarlyWarningJob;
use App\Jobs\Threads\ApplyThreadCoOwnerDecisionJob;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\ActionRun;
use App\Models\Artifact;
use App\Models\Connection;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\User;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../../Support/App/ChangesHelpers.php';

beforeEach(function () {
    Queue::fake();
    Process::fake(['*' => Process::result(exitCode: 0)]);
    Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'api', 'is_active' => true]);
    $this->user = User::factory()->create(['name' => 'Test person']);
    $this->headers = phoneHeadersFor($this->user);
});

/**
 * Runs the queued job of a 202 answer and returns the run as it ended.
 */
function finishedThreadRun($response, string $jobClass): ActionRun
{
    $response->assertStatus(202);
    runPushedJobs($jobClass);

    return ActionRun::query()->findOrFail($response->json('run.id'));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function appActionTask(User $user, array $attributes = []): YakTask
{
    return YakTask::factory()->create([
        'mode' => TaskMode::Fix, 'repo' => 'web', 'pr_url' => null, 'status' => TaskStatus::Failed, 'started_by_user_id' => $user->id,
        ...$attributes,
    ]);
}

function appActionThread(YakTask $task): Thread
{
    return Thread::query()->findOrFail($task->thread_id);
}

function appActionBody(string $route): array
{
    return match ($route) {
        'move', 'repository-answer' => ['repo' => 'api'],
        'co-owner/request-changes' => ['feedback' => 'Please keep the old webhook path.'],
        'co-owner/tag' => ['user_id' => User::query()->value('id')],
        default => [],
    };
}

it('answers a thread without a fitting task with its nothing-to code', function () {
    $thread = Thread::factory()->create(['repo' => 'web']);
    $codes = [
        'retry' => 'nothing_to_retry',
        'setup-and-continue' => 'nothing_to_retry',
        'cancel' => 'nothing_to_cancel',
        'move' => 'nothing_to_move',
        'request-review' => 'nothing_to_review',
        'retry-render' => 'nothing_to_render',
        'repository-answer' => 'nothing_to_answer',
        'co-owner/approve' => 'nothing_to_decide',
        'co-owner/request-changes' => 'nothing_to_decide',
        'co-owner/reject' => 'nothing_to_decide',
        'co-owner/withdraw' => 'nothing_to_decide',
        'co-owner/check-access' => 'nothing_to_decide',
        'co-owner/tag' => 'nothing_to_decide',
        'co-owner/decline' => 'nothing_to_decide',
    ];

    foreach ($codes as $route => $code) {
        $response = $this->postJson(appThreadPath($thread, "/{$route}"), appActionBody($route), $this->headers)
            ->assertStatus(422)->assertJsonPath('error', $code);

        expect($response->json('message'))->toStartWith('This thread has nothing to ');
    }
});

it('refuses a closed thread before it looks at the body', function () {
    $task = appActionTask($this->user, ['pr_url' => 'https://github.com/o/r/pull/1', 'early_warning' => ['areas' => [], 'state' => 'shown']]);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'repository_id' => Repository::factory()->create()->id]);
    $thread = appActionThread($task);
    $thread->update(['status' => 'closed', 'closed_at' => now(), 'close_reason' => 'merged']);

    foreach (['retry', 'setup-and-continue', 'cancel', 'move', 'request-review', 'retry-render', 'co-owner/approve', 'co-owner/tag'] as $route) {
        $this->postJson(appThreadPath($thread, "/{$route}"), appActionBody($route), $this->headers)
            ->assertStatus(409)->assertJsonPath('error', 'thread_closed')->assertJsonPath('message', 'This thread is closed.');
    }
    foreach (['move', 'repository-answer'] as $route) {
        $this->postJson(appThreadPath($thread, "/{$route}"), [], $this->headers)->assertStatus(409)->assertJsonPath('error', 'thread_closed');
    }

    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
    Queue::assertNothingPushed();
});

it('asks for a repository on a thread without one', function () {
    $task = appActionTask($this->user, ['pr_url' => 'https://github.com/o/r/pull/1']);
    $thread = appActionThread($task);
    $thread->update(['repo' => Thread::UNKNOWN_REPOSITORY]);

    foreach (['retry', 'setup-and-continue', 'request-review', 'retry-render'] as $route) {
        $this->postJson(appThreadPath($thread, "/{$route}"), [], $this->headers)
            ->assertStatus(409)->assertJsonPath('error', 'no_repository')->assertJsonPath('message', 'Pick a repository first.');
    }

    Queue::assertNothingPushed();
});

it('retries the failed head task and answers with the thread show', function () {
    $task = appActionTask($this->user, ['error_log' => 'boom', 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Stopped.']);
    $thread = appActionThread($task);

    $response = $this->postJson(appThreadPath($thread, '/retry'), [], $this->headers)->assertStatus(202)
        ->assertJsonPath('status', 'queued')
        ->assertJsonPath('thread.id', $thread->public_id)
        ->assertJsonPath('run.kind', 'task.retry')
        ->assertJsonStructure(['messages', 'composer', 'request', 'runDetails']);
    Queue::assertNotPushed(RunYakJob::class);

    expect(finishedThreadRun($response, RunThreadTaskActionJob::class)->status)->toBe('done');
    Queue::assertPushed(RunYakJob::class, 1);
    expect($task->fresh()->status)->toBe(TaskStatus::Pending)->and($task->fresh()->stop_kind)->toBeNull();

    $second = $this->postJson(appThreadPath($thread, '/retry'), [], $this->headers)->assertStatus(202);
    finishedThreadRun($second, RunThreadTaskActionJob::class);
    Queue::assertPushed(RunYakJob::class, 1);
});

it('refuses to retry or cancel a finished task with the task code', function () {
    $task = appActionTask($this->user, ['status' => TaskStatus::Success]);
    $thread = appActionThread($task);

    $this->postJson(appThreadPath($thread, '/cancel'), [], $this->headers)->assertStatus(409)->assertJsonPath('error', 'task_not_cancellable');
    $run = finishedThreadRun($this->postJson(appThreadPath($thread, '/retry'), [], $this->headers), RunThreadTaskActionJob::class);

    expect($run->status)->toBe('failed')->and($run->result['reason'])->toBe('task_not_retryable');
});

it('cancels the head task once for two requests', function () {
    $sandbox = Mockery::mock(IncusSandboxManager::class)->makePartial();
    $sandbox->shouldReceive('destroy')->once();
    $this->app->instance(IncusSandboxManager::class, $sandbox);
    $task = appActionTask($this->user, ['status' => TaskStatus::Running]);
    $thread = appActionThread($task);

    $this->postJson(appThreadPath($thread, '/cancel'), [], $this->headers)->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('stopped.kind', 'cancelled');
    $this->postJson(appThreadPath($thread, '/cancel'), [], $this->headers)->assertOk()->assertJsonPath('status', 'cancelled');

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled);
});

it('moves a private task into a new private thread that keeps the sensitive data it read', function () {
    $task = appActionTask($this->user);
    $old = appActionThread($task);
    $old->forceFill(['visibility' => 'private', 'owner_user_id' => $this->user->id])->save();
    $connection = Connection::factory()->sensitive()->create();
    ThreadConnectionUse::factory()->create(['root_thread_id' => $old->id, 'connection_id' => $connection->id]);

    $response = $this->postJson(appThreadPath($old, '/move'), ['repo' => 'api'], $this->headers)->assertOk()
        ->assertJsonPath('status', 'moved')->assertJsonPath('thread.repo', 'api');

    $new = appActionThread($task->fresh());
    expect($new->id)->not->toBe($old->id)
        ->and($response->json('thread.id'))->toBe($new->public_id)
        ->and($new->visibility->value)->toBe('private')
        ->and(ThreadConnectionUse::query()->where(['root_thread_id' => $new->id, 'connection_id' => $connection->id])->exists())->toBeTrue()
        ->and($old->fresh()->isOpen())->toBeFalse()
        ->and($task->fresh()->repo)->toBe('api');
});

it('attaches the repository on move when the thread has none and keeps its id', function () {
    $task = appActionTask($this->user, ['repo' => Thread::UNKNOWN_REPOSITORY]);
    $thread = appActionThread($task);
    $thread->update(['repo' => Thread::UNKNOWN_REPOSITORY]);

    $this->postJson(appThreadPath($thread, '/move'), ['repo' => 'api'], $this->headers)->assertOk()
        ->assertJsonPath('thread.id', $thread->public_id)->assertJsonPath('thread.repo', 'api')->assertJsonPath('thread.hasRepository', true);
});

it('validates the repository to move to', function () {
    $task = appActionTask($this->user);
    $path = appThreadPath(appActionThread($task), '/move');

    foreach ([[], ['repo' => 'example/old'], ['repo' => ['a']]] as $body) {
        $this->postJson($path, $body, $this->headers)
            ->assertStatus(422)->assertJsonPath('error', 'validation_failed')->assertJsonStructure(['details' => ['errors' => ['repo']]]);
    }

    expect($task->fresh()->repo)->toBe('web');
});

it('refuses to move to a repository the person cannot open on GitHub', function () {
    $task = appActionTask($this->user);
    $thread = appActionThread($task);
    askGitHubWhoOpensRepositories();
    letOpen(Repository::query()->where('slug', 'web')->sole(), RepositoryPermission::Write, $this->user);

    $this->postJson(appThreadPath($thread, '/move'), ['repo' => 'api'], $this->headers)
        ->assertStatus(422)->assertJsonPath('error', 'validation_failed')->assertJsonPath('details.errors.repo.0', 'Repository not found or inactive.');

    expect($task->fresh()->repo)->toBe('web')->and($thread->fresh()->isOpen())->toBeTrue();
});

it('re-renders the walkthrough of the pull request task', function () {
    $task = appActionTask($this->user, ['status' => TaskStatus::Success, 'branch_name' => 'yak/x']);
    Artifact::factory()->for($task, 'task')->create(['role' => 'raw', 'type' => 'video']);
    $thread = appActionThread($task);

    $this->postJson(appThreadPath($thread, '/retry-render'), [], $this->headers)->assertOk()->assertJsonPath('status', 'rendering');
    $this->postJson(appThreadPath($thread, '/retry-render'), [], $this->headers)->assertOk()->assertJsonPath('status', 'rendering');

    Queue::assertPushed(RenderVideoJob::class, 1);
});

it('starts repository setup and marks the head task to continue', function () {
    $repository = Repository::factory()->create(['slug' => 'fresh', 'setup_status' => 'failed', 'sandbox_snapshot' => null, 'is_active' => true]);
    $task = appActionTask($this->user, ['repo' => $repository->slug, 'error_log' => 'not set up']);

    $this->postJson(appThreadPath(appActionThread($task), '/setup-and-continue'), [], $this->headers)->assertOk()->assertJsonPath('status', 'queued');

    Queue::assertPushed(SetupYakJob::class, 1);
    expect($task->fresh()->resume_after_setup_at)->not->toBeNull();
});

function appActionReviewTask(User $user): YakTask
{
    $privateKey = testRsaKey();
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 12345);
    linkGitHubPerson();
    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true, 'git_url' => 'https://github.com/acme/api.git', 'github_full_name' => 'acme/api']);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/pulls/77' => Http::response([
            'html_url' => 'https://github.com/acme/api/pull/77', 'number' => 77, 'title' => 'Some PR', 'body' => '', 'state' => 'open', 'draft' => false,
            'user' => ['login' => 'alex', 'id' => TEST_GITHUB_PERSON_ID], 'head' => ['ref' => 'feat/x', 'sha' => 'new-head-sha', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'base-sha'],
        ]),
    ]);

    return appActionTask($user, ['repo' => 'acme/api', 'status' => TaskStatus::Success, 'branch_name' => 'yak/x', 'pr_url' => 'https://github.com/acme/api/pull/77', 'pr_number' => 77]);
}

it('requests a review of the pull request of the thread and refuses a repeat while it runs', function () {
    $task = appActionReviewTask($this->user);
    $thread = appActionThread($task);

    $first = $this->postJson(appThreadPath($thread, '/request-review'), [], $this->headers)->assertStatus(202)->assertJsonPath('status', 'queued')->assertJsonPath('thread.id', $thread->public_id);
    expect(finishedThreadRun($first, RunThreadTaskActionJob::class)->status)->toBe('done');

    expect(YakTask::query()->where('mode', TaskMode::Review)->where('id', '!=', $task->id)->count())->toBe(1);

    $repeat = finishedThreadRun($this->postJson(appThreadPath($thread, '/request-review'), [], $this->headers), RunThreadTaskActionJob::class);
    expect($repeat->status)->toBe('failed');
    expect(YakTask::query()->where('mode', TaskMode::Review)->where('id', '!=', $task->id)->count())->toBe(1);
});

it('answers a thread without a pull request with nothing to review', function () {
    $task = appActionTask($this->user);

    $this->postJson(appThreadPath(appActionThread($task), '/request-review'), [], $this->headers)->assertStatus(422)->assertJsonPath('error', 'nothing_to_review');
});

/** @return array{0: Thread, 1: YakTask} */
function appActionWithoutRepository(User $requester, array $options): array
{
    $task = YakTask::factory()->create(['repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'started_by_user_id' => $requester->id, 'clarification_options' => $options, 'session_id' => null]);

    return [app(ThreadFactory::class)->forRequestWithoutRepository($task), $task];
}

it('attaches the chosen repository once and starts the run', function () {
    [$thread, $task] = appActionWithoutRepository($this->user, ['web']);
    $path = appThreadPath($thread, '/repository-answer');

    $this->postJson($path, ['repo' => 'api'], $this->headers)->assertStatus(409)->assertJsonPath('error', 'repository_not_offered');
    $this->postJson($path, [], $this->headers)->assertStatus(422)->assertJsonPath('error', 'validation_failed');
    expect($thread->fresh()->hasRepository())->toBeFalse();

    $this->postJson($path, ['repo' => 'web'], $this->headers)->assertOk()
        ->assertJsonPath('status', 'started')->assertJsonPath('thread.repo', 'web')->assertJsonPath('thread.hasRepository', true)->assertJsonPath('repositoryQuestion', null);
    $this->postJson($path, ['repo' => 'web'], $this->headers)->assertStatus(409)->assertJsonPath('error', 'repository_already_picked');

    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
    Queue::assertPushed(RunYakJob::class, 1);
});

it('does not attach a repository the person cannot open on GitHub', function () {
    [$thread, $task] = appActionWithoutRepository($this->user, ['web', 'api']);
    askGitHubWhoOpensRepositories();
    letOpen(Repository::query()->where('slug', 'web')->sole(), RepositoryPermission::Write, $this->user);

    $this->postJson(appThreadPath($thread, '/repository-answer'), ['repo' => 'api'], $this->headers)
        ->assertStatus(409)->assertJsonPath('error', 'repository_not_offered');

    expect($thread->fresh()->hasRepository())->toBeFalse()->and($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification);
    Queue::assertNotPushed(RunYakJob::class);
});

function appActionCoOwnerFakes(): void
{
    Http::fake(gitHubTokenFake() + [
        'api.github.com/user/4242' => Http::response(['login' => 'amorgan']),
        'api.github.com/repos/o/r/collaborators/*/permission' => fn () => Http::response(['role_name' => test()->gitHubRole]),
        'api.github.com/repos/o/r/pulls?*' => Http::response([]),
        'api.github.com/repos/o/r/pulls' => Http::response(['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7']),
        'api.github.com/repos/o/r/issues/*/labels' => Http::response([]),
        'api.github.com/repos/o/r/pulls/*/requested_reviewers' => Http::response([]),
        'api.github.com/repos/o/r/git/refs/*' => Http::response([], 204),
    ]);
}

/**
 * A task of `$requester` that waits for a co-owner of the repository `o/r`.
 *
 * @return array{0: YakTask, 1: CoOwnerRequest}
 */
function appActionHeldTask(User $requester, User $coOwner): array
{
    configureFakeGitHubApp();
    config()->set('yak.pr_title_writer.enabled', false);
    config()->set('app.url', 'https://yak.example.com');
    Bus::fake([SendCoOwnerMessagesJob::class, SendNotificationJob::class, RunFollowUpJob::class]);
    $repository = Repository::factory()->create(['slug' => 'o-r', 'github_full_name' => 'o/r', 'default_branch' => 'main']);
    $task = YakTask::factory()->awaitingCoOwner()->create(['repo' => 'o-r', 'branch_name' => 'yak/x', 'source' => 'slack', 'started_by_user_id' => $requester->id]);
    $request = CoOwnerRequest::factory()->create(['task_id' => $task->id, 'repository_id' => $repository->id, 'asked_user_ids' => [$coOwner->id]]);
    appActionCoOwnerFakes();

    return [$task, $request];
}

describe('co-owner decisions', function () {
    beforeEach(function () {
        $this->gitHubRole = 'write';
        $this->coOwner = User::factory()->withGitHub()->create(['name' => 'Alex Morgan']);
        $this->coOwnerHeaders = phoneHeadersFor($this->coOwner);
        [$this->task, $this->request] = appActionHeldTask($this->user, $this->coOwner);
        $this->thread = appActionThread($this->task);
    });

    it('approves, opens the pull request and answers a repeat the same', function () {
        $first = $this->postJson(appThreadPath($this->thread, '/co-owner/approve'), [], $this->coOwnerHeaders)->assertStatus(202)->assertJsonPath('status', 'queued');
        expect(finishedThreadRun($first, ApplyThreadCoOwnerDecisionJob::class)->status)->toBe('done');
        $repeat = $this->postJson(appThreadPath($this->thread, '/co-owner/approve'), [], $this->coOwnerHeaders);
        expect(finishedThreadRun($repeat, ApplyThreadCoOwnerDecisionJob::class)->status)->toBe('done')
            ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Approved);
    });

    it('requests changes, rejects and withdraws', function (string $decision, string $status, string $actor, array $body) {
        $headers = $actor === 'requester' ? $this->headers : $this->coOwnerHeaders;

        $run = finishedThreadRun($this->postJson(appThreadPath($this->thread, "/co-owner/{$decision}"), $body, $headers), ApplyThreadCoOwnerDecisionJob::class);

        expect($run->status)->toBe('done')->and($this->request->fresh()->status->value)->toBe($status);
    })->with([
        'request changes' => ['request-changes', 'changes_requested', 'co-owner', ['feedback' => 'Use the existing guard.']],
        'reject' => ['reject', 'rejected', 'co-owner', []],
        'withdraw' => ['withdraw', 'withdrawn', 'requester', []],
    ]);

    it('lets nobody decide without write access, and only the requester withdraw', function () {
        $this->gitHubRole = 'read';
        $refusals = ['approve' => 'no_write_access', 'request-changes' => 'no_write_access', 'reject' => 'no_write_access', 'withdraw' => 'not_requester'];

        foreach ($refusals as $decision => $reason) {
            $body = $decision === 'request-changes' ? ['feedback' => 'No.'] : [];
            $run = finishedThreadRun($this->postJson(appThreadPath($this->thread, "/co-owner/{$decision}"), $body, $this->coOwnerHeaders), ApplyThreadCoOwnerDecisionJob::class);

            expect($run->status)->toBe('failed')->and($run->result['reason'])->toBe($reason);
        }

        expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
    });

    it('needs feedback to request changes', function () {
        $this->postJson(appThreadPath($this->thread, '/co-owner/request-changes'), ['feedback' => ''], $this->coOwnerHeaders)
            ->assertStatus(422)->assertJsonPath('error', 'validation_failed')->assertJsonStructure(['details' => ['errors' => ['feedback']]]);
    });

    it('says that a decided request is already resolved', function () {
        $this->request->update(['status' => CoOwnerRequestStatus::Rejected]);

        $run = finishedThreadRun($this->postJson(appThreadPath($this->thread, '/co-owner/approve'), [], $this->coOwnerHeaders), ApplyThreadCoOwnerDecisionJob::class);

        expect($run->status)->toBe('failed')->and($run->result['reason'])->toBe('already_resolved');
    });

    it('forgets the cached write access on check again', function () {
        $key = "co-owner-write-access:{$this->request->repository_id}:4242";
        RemoteRead::put($key, 'read');

        $this->postJson(appThreadPath($this->thread, '/co-owner/check-access'), [], $this->coOwnerHeaders)->assertOk()->assertJsonPath('status', 'checked');

        expect(RemoteRead::peek($key, 600))->toBeNull();
    });

    it('decides on the task that holds the latest request, not on the head task', function () {
        $head = YakTask::factory()->create(['thread_id' => $this->thread->id, 'parent_task_id' => $this->task->id, 'repo' => 'o-r']);

        finishedThreadRun($this->postJson(appThreadPath($this->thread, '/co-owner/reject'), [], $this->coOwnerHeaders), ApplyThreadCoOwnerDecisionJob::class);

        expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Rejected)->and($head->fresh()->status)->not->toBe($this->task->fresh()->status);
    });
});

describe('early warning', function () {
    beforeEach(function () {
        configureFakeGitHubApp();
        config()->set('app.url', 'https://yak.example.com');
        $this->repository = Repository::factory()->create(['slug' => 'o-r', 'github_full_name' => 'o/r']);
        $this->warned = YakTask::factory()->create(['repo' => 'o-r', 'started_by_user_id' => $this->user->id, 'early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown']]);
        $this->warnedThread = appActionThread($this->warned);
        $this->writer = User::factory()->withGitHub(1, 'a')->create(['name' => 'Wanda Writer']);
        RemoteRead::put("co-owner-write-access:{$this->repository->id}:1", 'write');
    });

    it('lists the candidates and lets the requester tag one', function () {
        $this->getJson(appThreadPath($this->warnedThread, '/co-owner/candidates'), $this->headers)->assertOk()->assertJsonPath('state', 'loading');
        runPushedJobs(RefreshRemoteReadJob::class);
        $this->getJson(appThreadPath($this->warnedThread, '/co-owner/candidates'), $this->headers)->assertOk()
            ->assertJsonStructure(['candidates', 'isComplete'])
            ->assertJsonFragment(['id' => $this->writer->id, 'name' => 'Wanda Writer']);

        $run = finishedThreadRun($this->postJson(appThreadPath($this->warnedThread, '/co-owner/tag'), ['user_id' => $this->writer->id], $this->headers), AnswerThreadEarlyWarningJob::class);

        expect($run->status)->toBe('done')->and($this->warned->fresh()->tagged_co_owner_user_id)->toBe($this->writer->id);
    });

    it('lets only the requester decline', function () {
        $refused = finishedThreadRun($this->postJson(appThreadPath($this->warnedThread, '/co-owner/decline'), [], phoneHeadersFor($this->writer)), AnswerThreadEarlyWarningJob::class);
        expect($refused->status)->toBe('failed')->and($refused->result['reason'])->toBe('not_requester')
            ->and($this->warned->fresh()->early_warning['state'])->toBe('shown');

        expect(finishedThreadRun($this->postJson(appThreadPath($this->warnedThread, '/co-owner/decline'), [], $this->headers), AnswerThreadEarlyWarningJob::class)->status)->toBe('done');
        expect($this->warned->fresh()->early_warning['state'])->toBe('declined');
    });
});

describe('the installed app keeps its task routes for a task whose thread is open', function () {
    it('retries', function () {
        $task = appActionTask($this->user);
        expect(appActionThread($task)->isOpen())->toBeTrue();

        $this->postJson(appTaskPath($task, '/retry'), [], $this->headers)->assertStatus(202)->assertJsonPath('status', 'queued');
        runPushedJobs(RunThreadTaskActionJob::class);

        expect($task->fresh()->status)->toBe(TaskStatus::Pending);
    });

    it('cancels', function () {
        $sandbox = Mockery::mock(IncusSandboxManager::class)->makePartial();
        $sandbox->shouldReceive('destroy')->once();
        $this->app->instance(IncusSandboxManager::class, $sandbox);
        $task = appActionTask($this->user, ['status' => TaskStatus::Running]);

        $this->postJson(appTaskPath($task, '/cancel'), [], $this->headers)->assertOk()->assertExactJson(['status' => 'cancelled']);

        expect($task->fresh()->status)->toBe(TaskStatus::Cancelled);
    });

    it('re-runs a review', function () {
        $privateKey = testRsaKey();
        config()->set('yak.channels.github.app_id', '999');
        config()->set('yak.channels.github.private_key', $privateKey);
        config()->set('yak.channels.github.installation_id', 12345);
        Http::fake([
            'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String()]),
            'api.github.com/repos/web/pulls/41' => Http::response(['number' => 41, 'head' => ['sha' => 'abc', 'ref' => 'feat/x'], 'base' => ['sha' => 'def', 'ref' => 'main']]),
        ]);
        $task = appActionTask($this->user, ['mode' => TaskMode::Review, 'status' => TaskStatus::Success, 'context' => json_encode(['pr_number' => 41])]);

        $this->postJson(appTaskPath($task, '/rerun-review'), [], $this->headers)->assertStatus(202)->assertJsonPath('status', 'queued');
        runPushedJobs(RunThreadTaskActionJob::class);

        expect($task->fresh()->status)->toBe(TaskStatus::Pending);
    });

    it('re-renders', function () {
        $task = appActionTask($this->user, ['status' => TaskStatus::Success]);
        Artifact::factory()->for($task, 'task')->create(['role' => 'raw', 'type' => 'video']);

        $this->postJson(appTaskPath($task, '/retry-render'), [], $this->headers)->assertOk()->assertExactJson(['status' => 'rendering']);

        Queue::assertPushed(RenderVideoJob::class, 1);
    });

    it('reroutes', function () {
        $task = appActionTask($this->user);
        $sandbox = Mockery::mock(IncusSandboxManager::class);
        $sandbox->shouldReceive('destroy')->zeroOrMoreTimes();
        $this->app->instance(IncusSandboxManager::class, $sandbox);

        $this->postJson(appTaskPath($task, '/reroute'), ['repo' => 'api'], $this->headers)->assertOk()->assertExactJson(['status' => 'moved']);

        expect($task->fresh()->repo)->toBe('api');
    });

    it('answers questions', function () {
        $task = YakTask::factory()->withClarificationQuestions()->create(['started_by_user_id' => $this->user->id]);

        $this->postJson(appTaskPath($task, '/clarification-answers'), ['answers' => ['scope' => ['choices' => ['Small'], 'other' => null]]], $this->headers)->assertOk()->assertExactJson(['status' => 'sent']);

        Queue::assertPushed(RunYakJob::class, 1);
    });

    it('decides as co-owner', function (string $decision, string $status, array $body) {
        $this->gitHubRole = 'write';
        $user = User::factory()->withGitHub()->create(['name' => 'Test person']);
        [$task, $request] = appActionHeldTask($user, $user);
        expect(appActionThread($task)->isOpen())->toBeTrue();

        $this->postJson(appTaskPath($task, "/co-owner/{$decision}"), $body, phoneHeadersFor($user))->assertStatus(202)->assertJsonPath('status', 'queued');
        runPushedJobs(ApplyThreadCoOwnerDecisionJob::class);

        expect($request->fresh()->status->value)->toBe($status);
    })->with([
        'approve' => ['approve', 'approved', []],
        'request changes' => ['request-changes', 'changes_requested', ['feedback' => 'Use the existing guard.']],
        'reject' => ['reject', 'rejected', []],
        'withdraw' => ['withdraw', 'withdrawn', []],
    ]);

    it('lists candidates, tags and declines', function () {
        configureFakeGitHubApp();
        config()->set('app.url', 'https://yak.example.com');
        $repository = Repository::factory()->create(['slug' => 'o-r', 'github_full_name' => 'o/r']);
        $warning = ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown'];
        $warned = YakTask::factory()->create(['repo' => 'o-r', 'started_by_user_id' => $this->user->id, 'early_warning' => $warning]);
        $declined = YakTask::factory()->create(['repo' => 'o-r', 'started_by_user_id' => $this->user->id, 'early_warning' => $warning]);
        $writer = User::factory()->withGitHub(1, 'a')->create(['name' => 'Wanda Writer']);
        RemoteRead::put("co-owner-write-access:{$repository->id}:1", 'write');

        $this->getJson(appTaskPath($warned, '/co-owner/candidates'), $this->headers)->assertOk();
        runPushedJobs(RefreshRemoteReadJob::class);
        $this->getJson(appTaskPath($warned, '/co-owner/candidates'), $this->headers)->assertOk()->assertJsonFragment(['id' => $writer->id]);
        $this->postJson(appTaskPath($warned, '/co-owner/tag'), ['user_id' => $writer->id], $this->headers)->assertStatus(202)->assertJsonPath('status', 'queued');
        $this->postJson(appTaskPath($declined, '/co-owner/decline'), [], $this->headers)->assertStatus(202)->assertJsonPath('status', 'queued');
        runPushedJobs(AnswerThreadEarlyWarningJob::class);

        expect($warned->fresh()->tagged_co_owner_user_id)->toBe($writer->id)
            ->and($declined->fresh()->early_warning['state'])->toBe('declined');
    });

    it('lists the task and shows it', function () {
        $task = YakTask::factory()->awaitingClarification()->create(['started_by_user_id' => $this->user->id]);

        $this->getJson('/api/app/v1/tasks', $this->headers)->assertOk();
        $this->getJson(appTaskPath($task), $this->headers)->assertOk();
    });
});
