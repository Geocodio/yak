<?php

use App\Ai\Agents\ConcernClassifier;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\PostScopeWideningCommentJob;
use App\Jobs\RecordThreadStatesJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ConcernCheck;
use App\Services\CoOwner\CoOwnerDecisions;
use App\Services\CoOwner\CoOwnerGate;
use App\Services\CoOwner\CoOwnerResolver;
use App\Services\CoOwner\GitHubWriteAccess;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Ai;

beforeEach(function (): void {
    configureFakeGitHubApp();
    Bus::fake([SendCoOwnerMessagesJob::class, RecordThreadStatesJob::class, PostScopeWideningCommentJob::class]);
    $this->repository = Repository::factory()->create(['github_full_name' => 'o/r', 'default_branch' => 'main']);
    $this->task = YakTask::factory()->awaitingCi()->create(['repo' => $this->repository->slug, 'branch_name' => 'yak/x', 'started_by_user_id' => null, 'source' => 'slack', 'mode' => TaskMode::Fix]);
    holdGateSettings();
    $this->owner = User::factory()->create();
    $this->attempts = [['entry' => '@priya', 'kind' => 'user', 'outcome' => 'matched']];
    $this->mock(CoOwnerResolver::class, fn ($mock) => $mock->shouldReceive('resolve')->andReturn(['users' => [$this->owner], 'attempts' => $this->attempts]));
});

function holdGateSettings(string $mode = 'enforce', ?string $riskProfile = null): void
{
    fakeYakFiles(['config.yml' => "version: 1\nco_owner_gate:\n  mode: {$mode}\n", 'risk-profile.yml' => $riskProfile ?? concernsYaml()]);
}

/**
 * @param  list<string|array<string, mixed>>  $files  a path, or a whole GitHub compare entry
 * @param  list<array<string, mixed>>  $openPullRequests
 */
function holdGateGitHub(array $files, int $compareStatus = 200, array $openPullRequests = []): void
{
    $files = array_map(fn (string|array $file): array => [
        'status' => 'modified', 'additions' => 4, 'deletions' => 1, 'patch' => '@@ -1 +1 @@',
        ...(is_string($file) ? ['filename' => $file] : $file),
    ], $files);

    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/o/r/compare/*' => Http::response(['files' => $files], $compareStatus),
        'api.github.com/repos/o/r/pulls?*' => Http::response($openPullRequests),
        'api.github.com/repos/o/r/pulls/7' => Http::response([]),
        'api.github.com/graphql' => Http::response([]),
        'api.github.com/app' => Http::response([]),
        'api.github.com/repos/o/r/branches/yak%2Fx' => Http::response([]),
    ]);
}

/** @return list<string> */
function holdGateFiles(int $count): array
{
    return array_map(fn (int $number): string => "docs/f{$number}.md", range(1, $count));
}

/** @param  list<string>  $touched */
function holdGateClassifier(array $touched = [], bool $isUncertain = false, string $evidence = 'charges a card'): void
{
    Ai::fakeAgent(ConcernClassifier::class, array_fill(0, 2, [
        'touched_concerns' => array_map(fn (string $name): array => ['name' => $name, 'evidence' => $evidence], $touched),
        'change_kind' => 'no_runtime_change',
        'is_uncertain' => $isUncertain,
    ]));
}

function holdGate(?YakTask $task = null, mixed ...$arguments): ?CoOwnerRequest
{
    return app(CoOwnerGate::class)->hold($task ?? test()->task->fresh(), test()->repository->fresh(), ...$arguments);
}

/** @return array<string, bool> */
function holdGateHeldFiles(CoOwnerRequest $request): array
{
    return array_column($request->changed_files, 'isHeld', 'path');
}

it('holds a change it cannot clear, with the reason and the held files', function (array $files, ?string $riskProfile, array $reasons, array $held, int $status = 200): void {
    holdGateSettings(riskProfile: $riskProfile);
    Ai::fakeAgent(ConcernClassifier::class, []);
    holdGateGitHub($files, $status);

    $request = holdGate();

    expect($request->hold_reasons)->toBe($reasons)
        ->and(holdGateHeldFiles($request))->toBe($held)
        ->and($request->asked_user_ids)->toBe([$this->owner->id])
        ->and($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
    Ai::assertAgentNotPrompted(ConcernClassifier::class, fn (): bool => true);
})->with([
    'the compare call fails' => [['src/a.php'], null, ['compare_failed'], [], 500],
    'GitHub does not know the branch' => [['src/a.php'], null, ['compare_failed'], [], 404],
    'a floor path holds only itself' => [['.github/workflows/ci.yml', 'src/a.php'], null, ['floor'], ['.github/workflows/ci.yml' => true, 'src/a.php' => false]],
    'a file renamed away from a floor path' => [[['filename' => 'docs/old.md', 'previous_filename' => 'AGENTS.md', 'status' => 'renamed'], 'src/a.php'], null, ['floor'], ['docs/old.md' => true, 'src/a.php' => false]],
]);

it('records no profile for a repository without a concerns file, under the shipped default mode', function (): void {
    config(['yak.co_owner_gate.default_mode' => (require config_path('yak.php'))['co_owner_gate']['default_mode']]);
    fakeYakFiles([]);
    holdGateGitHub(['docs/readme.md']);

    $request = holdGate();

    expect($request->hold_reasons)->toBe(['no_profile'])
        ->and($request->profile_source)->toBe('none')
        ->and($request->profile_commit_sha)->toBeNull()
        ->and($request->asked_user_ids)->toBe([$this->owner->id])
        ->and(holdGateHeldFiles($request))->toBe(['docs/readme.md' => true]);
});

it('holds a change of 300 files, the most that GitHub lists, without asking the classifier', function (string $source): void {
    $this->task->update(['source' => $source]);
    Ai::fakeAgent(ConcernClassifier::class, []);
    holdGateGitHub(holdGateFiles(300));

    $request = holdGate();

    expect($request->hold_reasons)->toBe(['listing'])
        ->and($request->file_count)->toBe(300)
        ->and($request->asked_user_ids)->toBe([$this->owner->id])
        ->and(array_unique(holdGateHeldFiles($request)))->toBe(['docs/f1.md' => true]);
    Ai::assertAgentNotPrompted(ConcernClassifier::class, fn (): bool => true);
})->with(['a person asked' => 'slack', 'an exempt alert' => 'sentry']);

it('passes 299 files that touch no concern', function (string $source): void {
    $this->task->update(['source' => $source]);
    holdGateClassifier();
    holdGateGitHub(holdGateFiles(299));

    expect(holdGate())->toBeNull()
        ->and(CoOwnerRequest::count())->toBe(0)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
})->with(['a person asked' => 'slack', 'an exempt alert' => 'sentry']);

it('holds every file when the classifier sees a concern or is unsure', function (array $touched, bool $isUncertain, array $areas): void {
    holdGateClassifier($touched, $isUncertain, str_repeat('x', 500));
    holdGateGitHub(['src/a.php', 'src/b.php']);

    $request = holdGate();

    expect($request->hold_reasons)->toBe(['concern'])
        ->and(holdGateHeldFiles($request))->toBe(['src/a.php' => true, 'src/b.php' => true])
        ->and($request->asked_user_ids)->toBe([$this->owner->id])
        ->and(array_column($request->matched_areas, 'name'))->toBe($areas);

    foreach ($request->matched_areas as $area) {
        expect(mb_strlen($area['rationale']))->toBe(300)
            ->and($area['risk'])->toBe('critical')
            ->and($area['paths'])->toBe(['src/a.php', 'src/b.php']);
    }
})->with([
    'a touched concern' => [['Customer charges and Stripe writes'], false, ['Customer charges and Stripe writes']],
    'unsure' => [[], true, []],
]);

it('passes without asking the classifier when the gate is off or the concern list is empty', function (string $mode, ?string $riskProfile): void {
    holdGateSettings($mode, $riskProfile);
    Ai::fakeAgent(ConcernClassifier::class, []);
    holdGateGitHub(['src/a.php']);

    expect(holdGate())->toBeNull()
        ->and(CoOwnerRequest::count())->toBe(0);
    Ai::assertAgentNotPrompted(ConcernClassifier::class, fn (): bool => true);
})->with([
    'gate off' => ['off', null],
    'empty concern list' => ['enforce', "version: 2\nconcerns: []\n"],
]);

it('judges research like any other change', function (): void {
    $this->task->update(['mode' => TaskMode::Research]);
    holdGateClassifier(['Customer charges and Stripe writes']);
    holdGateGitHub(['app/Billing/Charge.php']);

    expect(holdGate()->hold_reasons)->toBe(['concern']);
});

it('does not exempt a fix task for having an external id like that of a risk profile', function (): void {
    $this->task->update(['external_id' => 'risk-profile-abc', 'source' => 'dashboard']);
    holdGateClassifier(['Customer charges and Stripe writes']);
    holdGateGitHub(['src/a.php']);

    expect(holdGate()?->hold_reasons)->toBe(['concern']);
});

it('records what the hold is about, who was asked and until when', function (): void {
    $row = ThreadRepository::factory()->create();
    holdGateGitHub([
        ['filename' => 'AGENTS.md', 'status' => 'added', 'additions' => 7, 'deletions' => 0],
        ['filename' => 'src/gone.php', 'status' => 'removed', 'additions' => 0, 'deletions' => 9],
        ['filename' => 'src/new.php', 'previous_filename' => 'src/old.php', 'status' => 'renamed', 'additions' => 2, 'deletions' => 1],
        ['filename' => 'src/a.php', 'status' => 'changed'],
    ]);

    $task = $this->task->fresh();

    $request = holdGate($task, null, null, $row->id);

    expect($task->status)->toBe(TaskStatus::AwaitingCoOwner)
        ->and($request->fresh())
        ->status->toBe(CoOwnerRequestStatus::Pending)
        ->task_id->toBe($this->task->id)
        ->root_task_id->toBe($this->task->id)
        ->repository_id->toBe($this->repository->id)
        ->thread_repository_id->toBe($row->id)
        ->profile_source->toBe('file')
        ->profile_commit_sha->toBe(str_repeat('a', 40))
        ->additions->toBe(13)
        ->deletions->toBe(11)
        ->file_count->toBe(4)
        ->asked_user_ids->toBe([$this->owner->id])
        ->ask_attempts->toBe($this->attempts)
        ->and(array_column($request->changed_files, 'status', 'path'))->toBe(['AGENTS.md' => 'new', 'src/gone.php' => 'removed', 'src/new.php' => 'renamed', 'src/a.php' => 'modified'])
        ->and(array_column($request->changed_files, 'previousPath'))->toBe([null, null, 'src/old.php', null])
        ->and($request->held_at->equalTo(now()))->toBeTrue()
        ->and($request->expires_at->equalTo(now()->addDays(7)))->toBeTrue()
        ->and($this->task->logs()->where('message', 'CI passed, held for co-owner')->sole()->metadata)->toBe(['co_owner_request_id' => $request->id, 'hold_reasons' => ['floor']]);
    Bus::assertDispatched(SendCoOwnerMessagesJob::class, fn (SendCoOwnerMessagesJob $job): bool => $job->event === 'held');
});

it('holds and asks nobody when judging throws', function (): void {
    $this->mock(ConcernCheck::class, fn ($mock) => $mock->shouldReceive('check')->andThrow(new RuntimeException('boom')));
    $this->mock(CoOwnerResolver::class, fn ($mock) => $mock->shouldNotReceive('resolve'));
    holdGateGitHub(['src/a.php']);
    Exceptions::fake();

    $request = holdGate();

    Exceptions::assertReported(RuntimeException::class);
    expect($request->hold_reasons)->toBe(['gate_error'])
        ->and($request->asked_user_ids)->toBe([]);
});

it('still holds when the owners cannot be resolved, and records that', function (): void {
    $this->mock(CoOwnerResolver::class, fn ($mock) => $mock->shouldReceive('resolve')->andThrow(new RuntimeException('boom')));
    holdGateGitHub(['AGENTS.md']);
    Exceptions::fake();

    $request = holdGate();

    Exceptions::assertReported(RuntimeException::class);
    expect($request->ask_attempts)->toBe([['entry' => 'owners', 'kind' => 'codeowners', 'outcome' => 'error']])
        ->and($request->asked_user_ids)->toBe([]);
});

it('holds a task that already finished', function (): void {
    $this->task->update(['status' => TaskStatus::Success, 'completed_at' => now()]);
    holdGateGitHub(['AGENTS.md']);

    holdGate();

    expect($this->task->fresh())
        ->status->toBe(TaskStatus::AwaitingCoOwner)
        ->completed_at->toBeNull();
});

it('passes exempt work that leaves the config files of Yak alone', function (array $attributes, string $path): void {
    $this->task->update($attributes);
    Ai::fakeAgent(ConcernClassifier::class, []);
    holdGateGitHub([$path]);

    expect(holdGate())->toBeNull()
        ->and(CoOwnerRequest::count())->toBe(0);
})->with([
    'setup' => [['mode' => TaskMode::Setup], 'src/a.php'],
    'review' => [['mode' => TaskMode::Review], 'src/a.php'],
    'sentry' => [['source' => 'sentry'], 'src/a.php'],
    'flaky test' => [['source' => 'flaky-test'], 'src/a.php'],
    'sentry on a veto path that is no config file' => [['source' => 'sentry'], '.github/workflows/ci.yml'],
]);

it('holds exempt work that changes a config file of Yak, or that it cannot compare', function (array $attributes, int $status, array $reasons, array $held): void {
    $this->task->update($attributes);
    holdGateGitHub(['AGENTS.md', '.github/workflows/ci.yml'], $status);

    $request = holdGate();

    expect($request->hold_reasons)->toBe($reasons)
        ->and(holdGateHeldFiles($request))->toBe($held)
        ->and($request->asked_user_ids)->toBe([$this->owner->id]);
})->with([
    'sentry' => [['source' => 'sentry'], 200, ['floor'], ['AGENTS.md' => true, '.github/workflows/ci.yml' => false]],
    'setup' => [['mode' => TaskMode::Setup], 200, ['floor'], ['AGENTS.md' => true, '.github/workflows/ci.yml' => false]],
    'setup when the compare fails' => [['mode' => TaskMode::Setup], 500, ['compare_failed'], []],
]);

it('judges another branch on its own, exempt only when the caller says so', function (?bool $isExemptionApplied, ?array $reasons): void {
    $this->task->update(['mode' => TaskMode::Setup]);
    holdGateClassifier(['Customer charges and Stripe writes']);
    holdGateGitHub(['src/a.php']);

    $request = holdGate(null, 'yak/other', $isExemptionApplied);

    expect($request?->hold_reasons)->toBe($reasons)
        ->and($request?->task_id)->toBe($reasons === null ? null : $this->task->id)
        ->and($this->task->fresh()->branch_name)->toBe('yak/x');
    Http::assertSent(fn (Request $sent): bool => str_ends_with(urldecode($sent->url()), '/compare/main...yak/other'));
})->with([
    'not said' => [null, ['concern']],
    'exempt' => [true, null],
]);

it('treats an alert that a person joined as their change', function (bool $canWrite, string $path, ?array $reasons): void {
    $thread = Thread::factory()->create();
    $person = User::factory()->create();
    $this->task->update(['source' => 'sentry', 'thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $thread->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $person->id]);
    $this->mock(GitHubWriteAccess::class, fn ($mock) => $mock->shouldReceive('hasWriteAccess')->andReturn($canWrite));
    holdGateClassifier(['Customer charges and Stripe writes']);
    holdGateGitHub([$path]);

    expect(holdGate()?->hold_reasons)->toBe($reasons);
})->with([
    'without write access the change is judged' => [false, 'src/a.php', ['concern']],
    'with write access the change passes' => [true, 'src/a.php', null],
    'with write access a config file is still held' => [true, 'AGENTS.md', ['floor']],
]);

it('returns the same request for a held task, also to a run that loaded the task before the hold', function (bool $isStale): void {
    holdGateGitHub(['AGENTS.md']);
    $stale = $this->task->fresh();
    $first = holdGate();

    $second = holdGate($isStale ? $stale : null);

    expect($second->id)->toBe($first->id)
        ->and(CoOwnerRequest::count())->toBe(1)
        ->and($first->fresh()->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
    Bus::assertDispatchedTimes(SendCoOwnerMessagesJob::class, 1);
})->with(['fresh task' => false, 'stale task' => true]);

it('closes the old request when a retry is judged again', function (string $mode, int $requests): void {
    holdGateGitHub(['AGENTS.md']);
    $first = holdGate();
    YakTask::whereKey($this->task->id)->update(['status' => TaskStatus::AwaitingCi]);
    holdGateSettings($mode);

    $second = holdGate();

    expect($second?->status)->toBe($requests === 2 ? CoOwnerRequestStatus::Pending : null)
        ->and($first->fresh()->status)->toBe(CoOwnerRequestStatus::Superseded)
        ->and($first->fresh()->decided_at->equalTo(now()))->toBeTrue()
        ->and(CoOwnerRequest::count())->toBe($requests)
        ->and($this->task->fresh()->status)->toBe($requests === 2 ? TaskStatus::AwaitingCoOwner : TaskStatus::AwaitingCi);
})->with([
    'held again' => ['enforce', 2],
    'passes now' => ['off', 1],
]);

it('leaves the request of a still held task alone', function (string $mode, bool $isReturned): void {
    $request = CoOwnerRequest::factory()->create();
    holdGateSettings($mode);
    holdGateClassifier();
    holdGateGitHub(['src/a.php']);

    expect(holdGate($request->task)?->id)->toBe($isReturned ? $request->id : null)
        ->and($request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
})->with([
    'the gate is off now' => ['off', false],
    'the change looks clean now' => ['enforce', true],
]);

it('holds a config file of Yak for a writer when an outside text started the work', function (string $source, ?string $branch, bool $hasThread, bool $isOutside, ?array $reasons): void {
    $writer = User::factory()->create();
    $thread = $hasThread ? Thread::factory()->create() : null;
    if ($hasThread) {
        YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'dashboard', 'context' => json_encode([YakTask::STARTED_FROM_OUTSIDE_TEXT => $isOutside])]);
    }
    $this->task->update(['thread_id' => $thread?->id, 'started_by_user_id' => $writer->id, 'source' => $hasThread ? 'dashboard' : $source]);
    $this->mock(GitHubWriteAccess::class, fn ($mock) => $mock->shouldReceive('hasWriteAccess')->andReturn(true));
    holdGateGitHub(['AGENTS.md']);

    expect(holdGate(null, $branch)?->hold_reasons)->toBe($reasons);
})->with([
    'outside text earlier in the thread' => ['dashboard', null, true, true, ['floor']],
    'an alert on another branch' => ['sentry', 'yak/other', false, true, ['floor']],
    'only people earlier in the thread' => ['dashboard', null, true, false, null],
]);

it('opens no pull request while the change is held, and judges it again after new commits', function (): void {
    holdGateGitHub(['AGENTS.md']);

    CreatePullRequestJob::dispatchSync($this->task);
    $first = CoOwnerRequest::sole();

    expect($this->task->fresh()->pr_url)->toBeNull()
        ->and($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);

    app(CoOwnerDecisions::class)->reopenForCi($this->task->fresh());

    expect($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($first->fresh()->status)->toBe(CoOwnerRequestStatus::Superseded);
    Bus::assertDispatched(SendCoOwnerMessagesJob::class, fn (SendCoOwnerMessagesJob $job): bool => $job->event === 'resolved');

    CreatePullRequestJob::dispatchSync($this->task->fresh());

    expect(CoOwnerRequest::where('status', CoOwnerRequestStatus::Pending)->sole()->id)->not->toBe($first->id)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
    Http::assertNotSent(fn (Request $sent): bool => $sent->method() === 'POST' && str_ends_with($sent->url(), '/pulls'));
});

it('pushes to an open pull request without the gate, and checks for wider scope only after an approval', function (?CoOwnerRequestStatus $earlier): void {
    if ($earlier !== null) {
        CoOwnerRequest::factory()->create(['task_id' => $this->task->id, 'repository_id' => $this->repository->id, 'status' => $earlier]);
    }
    holdGateGitHub(['AGENTS.md'], openPullRequests: [['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7']]);

    CreatePullRequestJob::dispatchSync($this->task);

    expect($this->task->fresh()->pr_number)->toBe(7)
        ->and(CoOwnerRequest::count())->toBe($earlier === null ? 0 : 1);
    Http::assertNotSent(fn (Request $sent): bool => str_contains($sent->url(), '/compare/'));

    if ($earlier === CoOwnerRequestStatus::Approved) {
        Bus::assertDispatched(PostScopeWideningCommentJob::class, fn (PostScopeWideningCommentJob $job): bool => $job->prNumber === 7);
    } else {
        Bus::assertNotDispatched(PostScopeWideningCommentJob::class);
    }
})->with([
    'never held' => [null],
    'approved' => [CoOwnerRequestStatus::Approved],
    'expired' => [CoOwnerRequestStatus::Expired],
]);
