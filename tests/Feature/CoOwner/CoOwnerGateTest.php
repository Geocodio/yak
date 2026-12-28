<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TeleportState;
use App\Enums\TurnState;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\FlushSteeringMessagesJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Jobs\Threads\StartRepositoryTurnJob;
use App\Models\CoOwnerRequest;
use App\Models\Device;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadFileEdit;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ConcernCheck;
use App\Services\CoOwner\CoOwnerDecisions;
use App\Services\CoOwner\CoOwnerGate;
use App\Services\CoOwner\CoOwnerResolver;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\FollowUpTaskFactory;
use App\Services\Tasks\TaskActions;
use App\Services\Teleport\HeldEvents;
use App\Services\Threads\ThreadRequesters;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

function gateConfig(string $mode = 'enforce'): string
{
    return "version: 1\nco_owner_gate:\n  mode: {$mode}\n";
}

function gateCompare(array $files): array
{
    return ['api.github.com/repos/o/r/compare/*' => Http::response(['files' => $files])];
}

function gateFile(string $name, string $status = 'modified', array $extra = []): array
{
    return ['filename' => $name, 'status' => $status, 'additions' => 4, 'deletions' => 1, ...$extra];
}

beforeEach(function () {
    configureFakeGitHubApp();
    Bus::fake([SendCoOwnerMessagesJob::class]);
    $this->repository = Repository::factory()->create(['github_full_name' => 'o/r', 'default_branch' => 'main']);
    $this->task = YakTask::factory()->awaitingCi()->create(['repo' => $this->repository->slug, 'branch_name' => 'yak/x', 'started_by_user_id' => null, 'source' => 'slack', 'mode' => TaskMode::Fix]);
    fakeYakFiles(['config.yml' => gateConfig(), 'risk-profile.yml' => concernsYaml()]);
});

it('does not open the PR or notify a result when the job holds', function () {
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]) + ['api.github.com/repos/o/r/pulls*' => Http::response([])] + ['*' => Http::response([])]);

    CreatePullRequestJob::dispatchSync($this->task);

    expect($this->task->fresh()->pr_url)->toBeNull()
        ->and($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
    Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/pulls'));
});

it('holds when the compare call fails', function () {
    Http::fake(gitHubTokenFake() + ['api.github.com/repos/o/r/compare/*' => Http::response([], 500)]);

    $request = app(CoOwnerGate::class)->hold($this->task, $this->repository);

    expect($request->hold_reasons)->toBe(['compare_failed'])
        ->and($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
});

it('holds every change when the repository has no concerns file', function () {
    fakeYakFiles(['config.yml' => gateConfig()]);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('docs/readme.md')]));

    $request = app(CoOwnerGate::class)->hold($this->task, $this->repository);

    expect($request->hold_reasons)->toBe(['no_profile'])
        ->and($request->profile_source)->toBe('none');
});

it('holds without any setting in the repository', function () {
    config(['yak.co_owner_gate.default_mode' => (require config_path('yak.php'))['co_owner_gate']['default_mode']]);
    fakeYakFiles([]);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('docs/readme.md')]));

    expect(app(CoOwnerGate::class)->hold($this->task, $this->repository)->hold_reasons)->toBe(['no_profile']);
});

it('opens the PR when the gate is off', function () {
    fakeYakFiles(['config.yml' => gateConfig('off'), 'risk-profile.yml' => concernsYaml()]);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('src/a.php')]));

    expect(app(CoOwnerGate::class)->hold($this->task, $this->repository))->toBeNull();
});

it('opens the PR for exempt tasks', function (array $attributes) {
    $this->task->update($attributes);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('src/a.php')]));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository))->toBeNull();
})->with([
    'setup' => [['mode' => TaskMode::Setup]],
    'review' => [['mode' => TaskMode::Review]],
    'sentry' => [['source' => 'sentry']],
    'flaky-test' => [['source' => 'flaky-test']],
]);

it('opens the PR without a Co-owner line when the requester has write access', function () {
    $user = User::factory()->withGitHub()->create();
    $task = threadGateTask([$user]);
    $this->mock(GitHubWriteAccess::class, fn ($mock) => $mock->shouldReceive('hasWriteAccess')->andReturn(true));
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('src/a.php')]));

    expect(app(CoOwnerGate::class)->hold($task, $this->repository))->toBeNull();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/compare/'));
});

it('holds when the requester cannot be mapped to a user', function () {
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($this->task, $this->repository))->not->toBeNull();
});

it('is idempotent for a task that is already held', function () {
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    $first = app(CoOwnerGate::class)->hold($this->task, $this->repository);
    $second = app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository);

    expect($second->id)->toBe($first->id)->and(CoOwnerRequest::count())->toBe(1);
});

it('holds with gate_error when something unexpected throws', function () {
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('src/a.php')]));
    $this->mock(ConcernCheck::class, fn ($mock) => $mock->shouldReceive('check')->andThrow(new RuntimeException('boom')));

    $request = app(CoOwnerGate::class)->hold($this->task, $this->repository);

    expect($request->hold_reasons)->toBe(['gate_error'])
        ->and($request->asked_user_ids)->toBe([]);
});

it('takes the existing-PR path for follow-ups without running the gate', function () {
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/o/r/pulls*' => Http::response([['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7']]),
        '*' => Http::response([]),
    ]);

    CreatePullRequestJob::dispatchSync($this->task);

    expect(CoOwnerRequest::count())->toBe(0)
        ->and($this->task->fresh()->pr_number)->toBe(7);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/compare/'));
});

it('gates a fix task whose external id starts with risk-profile-', function () {
    $this->task->update(['external_id' => 'risk-profile-abc']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository))->not->toBeNull();
});

it('holds an exempt task that touches a config floor path', function () {
    $this->task->update(['source' => 'sentry']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    $request = app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository);

    expect($request->hold_reasons)->toBe(['floor']);
});

it('opens the PR for an exempt task that touches no floor path', function () {
    $this->task->update(['source' => 'sentry']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('src/a.php')]));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository))->toBeNull();
});

it('opens the PR for an exempt task that touches only a veto path', function () {
    $this->task->update(['source' => 'sentry']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('.github/workflows/ci.yml')]));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository))->toBeNull();
});

it('holds an exempt task when the compare fails', function () {
    $this->task->update(['mode' => TaskMode::Setup]);
    Http::fake(gitHubTokenFake() + ['api.github.com/repos/o/r/compare/*' => Http::response([], 500)]);

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository)->hold_reasons)->toBe(['compare_failed']);
});

it('records an error attempt when the owners cannot be resolved', function () {
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));
    $this->mock(CoOwnerResolver::class, fn ($mock) => $mock->shouldReceive('resolve')->andThrow(new RuntimeException('boom')));

    $request = app(CoOwnerGate::class)->hold($this->task, $this->repository);

    expect($request->ask_attempts)->toContain(['entry' => 'owners', 'kind' => 'codeowners', 'outcome' => 'error']);
});

it('dispatches the messages job once for a repeated hold', function () {
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    app(CoOwnerGate::class)->hold($this->task, $this->repository);
    app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository);

    Bus::assertDispatchedTimes(SendCoOwnerMessagesJob::class, 1);
});

it('holds an exempt task whose compare lists 300 files', function () {
    $this->task->update(['source' => 'sentry']);
    Http::fake(gitHubTokenFake() + gateCompare(array_map(fn (int $i): array => gateFile("docs/f{$i}.md"), range(1, 300))));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository)->hold_reasons)->toBe(['listing']);
});

it('supersedes a stale pending request when the task is judged again after a retry', function () {
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]) + ['*' => Http::response([])]);
    $first = app(CoOwnerGate::class)->hold($this->task, $this->repository);
    YakTask::whereKey($this->task->id)->update(['status' => TaskStatus::AwaitingCi]);

    $second = app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository);

    expect($second->id)->not->toBe($first->id)
        ->and($first->fresh()->status)->toBe(CoOwnerRequestStatus::Superseded)
        ->and($second->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
});

it('keeps the pending request when a concurrent run holds the task from a stale in-memory copy', function () {
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]) + ['*' => Http::response([])]);
    $staleTask = $this->task->fresh();
    $first = app(CoOwnerGate::class)->hold($this->task, $this->repository);

    expect($staleTask->status)->toBe(TaskStatus::AwaitingCi);

    $second = app(CoOwnerGate::class)->hold($staleTask, $this->repository);

    expect($second->id)->toBe($first->id)
        ->and(CoOwnerRequest::where('task_id', $this->task->id)->count())->toBe(1)
        ->and($first->fresh()->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);

    Bus::assertDispatchedTimes(SendCoOwnerMessagesJob::class, 1);
});

it('closes the old pending request when a retry passes the gate', function () {
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]) + ['*' => Http::response([])]);
    $first = app(CoOwnerGate::class)->hold($this->task, $this->repository);
    YakTask::whereKey($this->task->id)->update(['status' => TaskStatus::AwaitingCi]);
    fakeYakFiles(['config.yml' => gateConfig('off'), 'risk-profile.yml' => concernsYaml()]);
    $repository = Repository::find($this->repository->id);

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $repository))->toBeNull()
        ->and($first->fresh()->status)->toBe(CoOwnerRequestStatus::Superseded);
});

it('leaves the pending request of a still-held task alone when the gate passes', function () {
    $request = CoOwnerRequest::factory()->create();
    fakeYakFiles(['config.yml' => gateConfig('off')]);

    expect(app(CoOwnerGate::class)->hold($request->task, $this->repository))->toBeNull()
        ->and($request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
});

it('closes the held request when new commits land and runs the gate again on the next CI result', function () {
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]) + ['*' => Http::response([])]);
    $first = app(CoOwnerGate::class)->hold($this->task, $this->repository);

    app(CoOwnerDecisions::class)->reopenForCi($this->task->fresh());

    expect($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($first->fresh()->status)->toBe(CoOwnerRequestStatus::Superseded);
    Bus::assertDispatched(SendCoOwnerMessagesJob::class, fn ($job) => $job->event === 'resolved');

    CreatePullRequestJob::dispatchSync($this->task->fresh());

    $second = CoOwnerRequest::where('status', CoOwnerRequestStatus::Pending)->first();
    expect($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner)
        ->and($second->id)->not->toBe($first->id);
});

it('holds an exempt change to a floor path with only the floor reason', function () {
    $this->task->update(['mode' => TaskMode::Setup]);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md'), gateFile('src/a.php')]));

    $request = app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository);

    expect($request->hold_reasons)->toBe(['floor'])
        ->and(collect($request->changed_files)->pluck('isHeld', 'path')->all())->toBe(['AGENTS.md' => true, 'src/a.php' => false]);
});

it('records the concerns file source and commit on a hold', function () {
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    $request = app(CoOwnerGate::class)->hold($this->task, $this->repository);

    expect($request->profile_source)->toBe('file')
        ->and($request->profile_commit_sha)->toBe('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
});

function threadGateTask(array $requesters): YakTask
{
    $thread = Thread::factory()->create();
    $task = test()->task;
    $starter = collect($requesters)->first(fn ($requester) => $requester instanceof User);
    $task->update(['thread_id' => $thread->id, 'started_by_user_id' => $starter?->id, 'source' => 'dashboard']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'started_at' => now()]);
    foreach ($requesters as $requester) {
        ThreadTurnMessage::factory()->create($requester instanceof User
            ? ['task_run_id' => $run->id, 'author_user_id' => $requester->id, 'author_name' => $requester->name]
            : ['task_run_id' => $run->id, 'author_name' => $requester, 'source' => 'linear']);
    }

    return $task->fresh();
}

function fakeThreadWriteAccess(array $loginsWithWrite): void
{
    test()->mock(GitHubWriteAccess::class, fn ($mock) => $mock->shouldReceive('hasWriteAccess')
        ->andReturnUsing(fn ($repository, User $user): bool => in_array($user->github_login, $loginsWithWrite, true)));
}

it('judges the change when one requester lacks write access', function () {
    $writer = User::factory()->withGitHub()->create(['github_login' => 'priya', 'github_id' => 1001]);
    $reader = User::factory()->withGitHub()->create(['github_login' => 'jonas', 'github_id' => 1002]);
    $task = threadGateTask([$writer, $reader]);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($task, $this->repository))->not->toBeNull();
    Http::assertSent(fn ($r) => str_contains($r->url(), '/compare/'));
});

it('judges the change when a requester has no Yak account', function () {
    $writer = User::factory()->withGitHub()->create(['github_login' => 'priya', 'github_id' => 1001]);
    $task = threadGateTask([$writer, 'Sam Example']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($task, $this->repository))->not->toBeNull();
    Http::assertSent(fn ($r) => str_contains($r->url(), '/compare/'));
});

it('passes when every requester has write access, checking each person once', function () {
    $first = User::factory()->withGitHub()->create(['github_login' => 'priya', 'github_id' => 1001]);
    $second = User::factory()->withGitHub()->create(['github_login' => 'jonas', 'github_id' => 1002]);
    $task = threadGateTask([$first, $second, $first]);
    $this->mock(GitHubWriteAccess::class, fn ($mock) => $mock->shouldReceive('hasWriteAccess')->twice()->andReturn(true));
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($task, $this->repository))->toBeNull();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/compare/'));
});

it('judges a thread task nobody asked for', function () {
    $task = threadGateTask([]);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($task, $this->repository))->not->toBeNull();
});

it('holds the change when the requester lookup throws', function () {
    $user = User::factory()->withGitHub()->create();
    $task = threadGateTask([$user]);
    $this->mock(GitHubWriteAccess::class, fn ($mock) => $mock->shouldReceive('hasWriteAccess')->andReturn(true));
    $this->mock(ThreadRequesters::class, fn ($mock) => $mock->shouldReceive('everyoneWhoAskedIn')->andThrow(new RuntimeException('boom')));
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('src/a.php')]));

    $request = app(CoOwnerGate::class)->hold($task, $this->repository);

    expect($request->hold_reasons)->toBe(['gate_error']);
});

function gateWriter(string $login, int $githubId): User
{
    return User::factory()->withGitHub()->create(['github_login' => $login, 'github_id' => $githubId]);
}

function gateRun(YakTask $task, Thread $thread, $startedAt = null): TaskRun
{
    return TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'started_at' => $startedAt ?? now()]);
}

function expectJudged(object $test): void
{
    expect(app(CoOwnerGate::class)->hold($test->task->fresh(), $test->repository))->not->toBeNull();
    Http::assertSent(fn ($r) => str_contains($r->url(), '/compare/'));
}

it('holds the shortcut when a person without write access steered a turn that started before a pull request opened', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'pr_opened_at' => now()->subMinutes(5)]);
    $run = gateRun($this->task, $thread, now()->subHour());
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_user_id' => $reader->id, 'author_name' => 'Jonas Lund', 'created_at' => now()->subMinutes(2)]);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when a pull request on another repository of the thread was opened after that person\'s request', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/other', 'pr_opened_at' => now()]);
    $run = gateRun($this->task, $thread, now()->subHour());
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_user_id' => $reader->id, 'author_name' => 'Jonas Lund']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when a person without write access asked in a sub-thread', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $root = Thread::factory()->create();
    $child = Thread::factory()->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    $this->task->update(['thread_id' => $root->id, 'started_by_user_id' => $writer->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $root)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $child)->id, 'author_user_id' => $reader->id, 'author_name' => 'Jonas Lund']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when the thread was started from Slack by a person with no Yak account', function () {
    $writer = gateWriter('priya', 1001);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'slack', 'slack_user_id' => 'U123']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when the person who started the conversation has no write access although every message author has', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $reader->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('passes when the starter and every requester in the family have write access', function () {
    $first = gateWriter('priya', 1001);
    $second = gateWriter('jonas', 1002);
    $root = Thread::factory()->create();
    $child = Thread::factory()->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    $this->task->update(['thread_id' => $child->id, 'started_by_user_id' => $first->id, 'source' => 'dashboard']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $root)->id, 'author_user_id' => $first->id, 'author_name' => 'Priya Nair']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $child)->id, 'author_user_id' => $second->id, 'author_name' => 'Jonas Lund']);
    $this->mock(GitHubWriteAccess::class, fn ($mock) => $mock->shouldReceive('hasWriteAccess')->twice()->andReturn(true));
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository))->toBeNull();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/compare/'));
});

it('holds the shortcut when a person with no Yak account replies from Slack after the run ended', function () {
    $writer = gateWriter('priya', 1001);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    $reply = YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $this->task->id, 'source' => 'slack', 'author_name' => 'Sam Example', 'author_user_id' => null, 'started_by_user_id' => $writer->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($reply, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when a steer from Linear carries no name', function () {
    $writer = gateWriter('priya', 1001);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id]);
    $run = gateRun($this->task, $thread);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'source' => 'linear', 'author_user_id' => null, 'author_name' => null]);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when a person without write access edited a file', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $root = Thread::factory()->create();
    $child = Thread::factory()->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    $this->task->update(['thread_id' => $root->id, 'started_by_user_id' => $writer->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $root)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    ThreadFileEdit::factory()->create(['thread_id' => $child->id, 'user_id' => $reader->id]);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when the person who edited a file no longer exists', function () {
    $writer = gateWriter('priya', 1001);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    ThreadFileEdit::factory()->create(['thread_id' => $thread->id, 'user_id' => null]);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('passes the shortcut when the file editor has write access', function () {
    $writer = gateWriter('priya', 1001);
    $editor = gateWriter('jonas', 1002);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    ThreadFileEdit::factory()->create(['thread_id' => $thread->id, 'user_id' => $editor->id]);
    fakeThreadWriteAccess(['priya', 'jonas']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository))->toBeNull();
});

it('holds the shortcut when a person without write access started a sub-thread', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $root = Thread::factory()->create();
    $child = Thread::factory()->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    $this->task->update(['thread_id' => $root->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    YakTask::factory()->create(['thread_id' => $child->id, 'source' => 'stack', 'started_by_user_id' => $reader->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $root)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when a follow-up task\'s author has no write access', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    $reply = YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $this->task->id, 'source' => 'slack', 'author_user_id' => $reader->id, 'started_by_user_id' => $writer->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($reply, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when an outside follow-up task carries no name at all', function () {
    $writer = gateWriter('priya', 1001);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    $reply = YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $this->task->id, 'source' => 'linear', 'author_user_id' => null, 'author_name' => null, 'slack_follow_up_user_id' => null, 'slack_user_id' => null, 'started_by_user_id' => $writer->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($reply, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('passes the shortcut when every author, starter and file editor in the family has write access', function () {
    $first = gateWriter('priya', 1001);
    $second = gateWriter('jonas', 1002);
    $root = Thread::factory()->create();
    $child = Thread::factory()->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    $this->task->update(['thread_id' => $root->id, 'started_by_user_id' => $first->id, 'source' => 'dashboard']);
    YakTask::factory()->create(['thread_id' => $child->id, 'source' => 'stack', 'started_by_user_id' => $second->id]);
    YakTask::factory()->create(['thread_id' => $root->id, 'source' => 'slack', 'author_user_id' => $second->id, 'started_by_user_id' => $first->id]);
    ThreadFileEdit::factory()->create(['thread_id' => $child->id, 'user_id' => $second->id]);
    $this->mock(GitHubWriteAccess::class, fn ($mock) => $mock->shouldReceive('hasWriteAccess')->twice()->andReturn(true));
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository))->toBeNull();
});

it('holds the shortcut when a request under a system source has an author without write access', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $this->task->id, 'source' => 'dashboard', 'author_user_id' => $reader->id, 'started_by_user_id' => $writer->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when a person without write access asked in the thread that /clear continued from', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $earlier = Thread::factory()->create();
    $thread = Thread::factory()->create(['continued_from_thread_id' => $earlier->id]);
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $earlier)->id, 'author_user_id' => $reader->id, 'author_name' => 'Jonas Lund']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when a person without write access teleported the thread', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    Teleport::factory()->down()->inState(TeleportState::Completed)->create(['thread_id' => $thread->id, 'device_id' => Device::factory()->create(['user_id' => $reader->id])->id]);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when a retry folded in a queued message from a person without write access', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    DB::table('drained_send_keys')->insert(['root_task_id' => $this->task->id, 'send_key' => (string) Str::uuid(), 'author_user_id' => $reader->id, 'message_uuid' => (string) Str::uuid(), 'created_at' => now()]);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('passes the shortcut for a thread started from Slack by a linked person with write access', function () {
    $writer = gateWriter('priya', 1001);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'source' => 'slack', 'slack_user_id' => 'U123', 'author_name' => 'Priya Nair', 'started_by_user_id' => $writer->id, 'author_user_id' => $writer->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair', 'source' => 'slack']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository))->toBeNull();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/compare/'));
});

it('passes the shortcut for a thread started from Linear by a linked person with write access', function () {
    $writer = gateWriter('priya', 1001);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'source' => 'linear', 'slack_user_id' => null, 'author_name' => 'Priya Nair', 'started_by_user_id' => $writer->id, 'author_user_id' => $writer->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair', 'source' => 'linear']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository))->toBeNull();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/compare/'));
});

it('passes the shortcut when a CI failure was handed to Claude', function () {
    $writer = gateWriter('priya', 1001);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    $run = gateRun($this->task, $thread);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'source' => 'ci', 'author_user_id' => null, 'author_name' => null]);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository))->toBeNull();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/compare/'));
});

it('passes the shortcut when Yak wrote a sub-thread by itself, and holds it when the hand-over names a person', function (?string $name, bool $passes) {
    $writer = gateWriter('priya', 1001);
    $root = Thread::factory()->create();
    $child = Thread::factory()->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    $this->task->update(['thread_id' => $child->id, 'started_by_user_id' => $writer->id, 'source' => 'stack']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $child)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Shah']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $child)->id, 'author_user_id' => null, 'author_name' => $name, 'source' => PendingSteeringMessage::STACK_SOURCE]);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository) === null)->toBe($passes);
})->with(['no person' => [null, true], 'a person without an account' => ['Sam Lee', false]]);

/**
 * A failed task whose only requester is the writer, with a reply queued by `$queue`, then a fresh retry through
 * the real TaskActions path, which folds that reply into the description the way a reply to a stopped task does.
 */
function retryWithQueuedReply(object $test, User $writer, Closure $queue): void
{
    Queue::fake();
    $thread = Thread::factory()->create();
    $test->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard', 'status' => TaskStatus::Failed, 'branch_name' => null]);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($test->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    $note = $queue($test->task->fresh());

    app(TaskActions::class)->retry($test->task->fresh(), note: $note);

    expect($test->task->fresh()->description)->toContain('Replies added in the thread since this request')
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
    $test->task->fresh()->update(['status' => TaskStatus::Running]);
}

it('holds the shortcut when a Slack reply from a person with no Yak account was folded into a retry', function () {
    $writer = gateWriter('priya', 1001);
    retryWithQueuedReply($this, $writer, fn (YakTask $task) => PendingSteeringMessage::queueFor($task, 'Also rename the button', 'slack', authorName: 'Sam Example'));
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when a linked person without write access had a queued reply folded into a retry', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    retryWithQueuedReply($this, $writer, fn (YakTask $task) => PendingSteeringMessage::queueFor($task, 'Also rename the button', 'slack', authorName: 'Jonas Lund', authorUserId: $reader->id));
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('holds the shortcut when a typed message with no send key was folded into a retry', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    retryWithQueuedReply($this, $writer, fn (YakTask $task) => PendingSteeringMessage::queueFor($task, 'Also rename the button', 'thread', authorName: 'Jonas Lund', authorUserId: $reader->id));
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('passes the shortcut when a folded reply came from a person with write access', function () {
    $writer = gateWriter('priya', 1001);
    $editor = gateWriter('jonas', 1002);
    retryWithQueuedReply($this, $writer, fn (YakTask $task) => PendingSteeringMessage::queueFor($task, 'Also rename the button', 'slack', authorName: 'Jonas Lund', authorUserId: $editor->id));
    fakeThreadWriteAccess(['priya', 'jonas']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository))->toBeNull();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/compare/'));
});

it('holds the shortcut when a later thread that continued from this one has a requester without write access', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $thread = Thread::factory()->create();
    $later = Thread::factory()->create(['continued_from_thread_id' => $thread->id]);
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $later)->id, 'author_user_id' => $reader->id, 'author_name' => 'Jonas Lund']);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

/**
 * A finished run of a thread the writer started, with an open pull request, whose queued replies `$queue` adds the
 * way the channels do; then the real flush starts the first waiting request as its own follow-up, which is about to
 * open its PR.
 */
function flushQueuedReplies(object $test, User $writer, Closure $queue): YakTask
{
    Queue::fake();
    $thread = Thread::factory()->create();
    $test->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    $run = gateRun($test->task, $thread);
    TaskRun::query()->where('thread_id', $thread->id)->update(['turn_state' => TurnState::Completed->value, 'finished_at' => now()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    $queue($test->task->fresh());
    YakTask::query()->whereKey($test->task->id)->update(['status' => TaskStatus::Success->value, 'pr_url' => 'https://github.com/o/r/pull/9', 'pr_number' => 9]);

    (new FlushSteeringMessagesJob($test->task->id))->handle(app(FollowUpTaskFactory::class));

    $child = YakTask::query()->where('parent_task_id', $test->task->id)->sole();
    $child->update(['status' => TaskStatus::Running]);

    return $child->fresh();
}

function expectFlushedJudged(YakTask $child, Repository $repository): void
{
    expect(app(CoOwnerGate::class)->hold($child, $repository))->not->toBeNull();
    Http::assertSent(fn ($r) => str_contains($r->url(), '/compare/'));
}

function expectFlushedPassed(YakTask $child, Repository $repository): void
{
    expect(app(CoOwnerGate::class)->hold($child, $repository))->toBeNull();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/compare/'));
}

it('passes the shortcut when a CI result arrived during a run', function () {
    $writer = gateWriter('priya', 1001);
    $child = flushQueuedReplies($this, $writer, fn (YakTask $task) => PendingSteeringMessage::queueFor($task, 'CI failed on an earlier push.', 'ci'));
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectFlushedPassed($child, $this->repository);
});

it('passes the shortcut when a linked teammate with write access replied in Slack during a run', function () {
    $writer = gateWriter('priya', 1001);
    $teammate = gateWriter('jonas', 1002);
    $child = flushQueuedReplies($this, $writer, fn (YakTask $task) => PendingSteeringMessage::queueFor($task, 'Also rename the button', 'slack', authorName: 'Jonas Lund', authorUserId: $teammate->id));
    fakeThreadWriteAccess(['priya', 'jonas']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectFlushedPassed($child, $this->repository);
});

it('holds the shortcut when a person with no Yak account replied in Slack during a run', function () {
    $writer = gateWriter('priya', 1001);
    $child = flushQueuedReplies($this, $writer, fn (YakTask $task) => PendingSteeringMessage::queueFor($task, 'Also delete the audit log', 'slack', authorName: 'Sam Example'));
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectFlushedJudged($child, $this->repository);
});

it('holds the shortcut when a linked person without write access replied during a run', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $child = flushQueuedReplies($this, $writer, fn (YakTask $task) => PendingSteeringMessage::queueFor($task, 'Also rename the button', 'slack', authorName: 'Jonas Lund', authorUserId: $reader->id));
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectFlushedJudged($child, $this->repository);
});

it('passes the shortcut when two linked teammates with write access replied during a run', function () {
    $writer = gateWriter('priya', 1001);
    $first = gateWriter('jonas', 1002);
    $second = gateWriter('sam', 1003);
    $child = flushQueuedReplies($this, $writer, function (YakTask $task) use ($first, $second): void {
        PendingSteeringMessage::queueFor($task, 'Keep the old column', 'slack', authorName: 'Jonas Lund', authorUserId: $first->id);
        PendingSteeringMessage::queueFor($task, 'Drop the old column', 'linear', authorName: 'Sam Example', authorUserId: $second->id);
    });
    fakeThreadWriteAccess(['priya', 'jonas', 'sam']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectFlushedPassed($child, $this->repository);
});

it('judges each of two requests on its own: the first sender has write access and the second, still waiting, lacks it', function () {
    $writer = gateWriter('priya', 1001);
    $first = gateWriter('jonas', 1002);
    $second = gateWriter('sam', 1003);
    $child = flushQueuedReplies($this, $writer, function (YakTask $task) use ($first, $second): void {
        PendingSteeringMessage::queueFor($task, 'Keep the old column', 'slack', authorName: 'Jonas Lund', authorUserId: $first->id);
        PendingSteeringMessage::queueFor($task, 'Drop the old column', 'linear', authorName: 'Sam Example', authorUserId: $second->id);
    });
    fakeThreadWriteAccess(['priya', 'jonas']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect($child->author_user_id)->toBe($first->id)
        ->and(PendingSteeringMessage::query()->sole()->author_user_id)->toBe($second->id);
    expectFlushedPassed($child, $this->repository);
});

it('holds the shortcut after a folded sender without write access deleted their account', function () {
    $writer = gateWriter('priya', 1001);
    $reader = gateWriter('jonas', 1002);
    $child = flushQueuedReplies($this, $writer, fn (YakTask $task) => PendingSteeringMessage::queueFor($task, 'Also rename the button', 'slack', authorName: 'Jonas Lund', authorUserId: $reader->id));
    $reader->delete();
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectFlushedJudged($child, $this->repository);
});

it('holds the shortcut for a steering task written before senders were recorded', function () {
    $writer = gateWriter('priya', 1001);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    ThreadTurnMessage::factory()->create(['task_run_id' => gateRun($this->task, $thread)->id, 'author_user_id' => $writer->id, 'author_name' => 'Priya Nair']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $this->task->id, 'source' => 'steering', 'author_user_id' => null, 'author_name' => null, 'started_by_user_id' => $writer->id, 'senders_recorded_at' => null]);
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expectJudged($this);
});

it('keeps the queued rows when recording the senders fails', function () {
    Queue::fake();
    $writer = gateWriter('priya', 1001);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard', 'status' => TaskStatus::Success, 'pr_url' => 'https://github.com/o/r/pull/9', 'pr_number' => 9]);
    PendingSteeringMessage::queueFor($this->task->fresh(), 'Also delete the audit log', 'slack', authorName: 'Sam Example');
    DB::beforeExecuting(function (string $query): void {
        if (str_starts_with(strtolower(ltrim($query)), 'insert') && str_contains($query, 'drained_send_keys')) {
            throw new RuntimeException('recording failed');
        }
    });

    Exceptions::fake();

    (new FlushSteeringMessagesJob($this->task->id))->handle(app(FollowUpTaskFactory::class));

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'recording failed');

    expect(PendingSteeringMessage::query()->where('root_task_id', $this->task->id)->count())->toBe(1)
        ->and(YakTask::query()->where('parent_task_id', $this->task->id)->exists())->toBeFalse()
        ->and(DB::table('drained_send_keys')->count())->toBe(0);
});

it('holds the shortcut when a person with write access only to a sibling repository asked through a /yak comment', function () {
    $writer = gateWriter('priya', 1001);
    $context = pendingRunYak(['source' => 'dashboard', 'started_by_user_id' => $writer->id, 'repo' => $this->repository->slug]);
    $this->task = $context['task'];
    YakTask::query()->whereKey($this->task->id)->update(['status' => TaskStatus::Running->value, 'branch_name' => 'yak/x']);
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
    $row = ThreadRepository::factory()->for($context['thread'])->changes()->withPullRequest(12)->create(['repo' => 'acme-web', 'branch' => 'yak/x']);

    (new StartRepositoryTurnJob($row->id, 'Repository: acme/web. Rename the field.', 5, 'outside-dev'))->handle(app(ThreadTurns::class), app(HeldEvents::class));

    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));
    expectJudged($this);
});

it('holds the shortcut when the task names a thread that cannot be loaded', function () {
    $writer = gateWriter('priya', 1001);
    $this->task->update(['started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    $task = $this->task->fresh();
    $task->thread_id = 999999;
    $task->syncOriginalAttribute('thread_id');
    fakeThreadWriteAccess(['priya']);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('AGENTS.md')]));

    expect(app(CoOwnerGate::class)->hold($task, $this->repository))->not->toBeNull();
    Http::assertSent(fn ($r) => str_contains($r->url(), '/compare/'));
});

it('judges a research task that has changes to publish like any other change', function () {
    $this->task->update(['mode' => TaskMode::Research]);
    Http::fake(gitHubTokenFake() + gateCompare([gateFile('app/Billing/Charge.php')]));

    expect(app(CoOwnerGate::class)->hold($this->task->fresh(), $this->repository)?->hold_reasons)->toBe(['concern']);
});
