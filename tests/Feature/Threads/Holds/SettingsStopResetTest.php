<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\RunnerState;
use App\Enums\StepHoldAnswer;
use App\Enums\ThreadKind;
use App\Enums\ThreadVisibility;
use App\Http\Controllers\Threads\ThreadSettingsResetController;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Threads\InspectSettingsStopJob;
use App\Jobs\Threads\RefreshHoldAnswerersJob;
use App\Jobs\Threads\ResetThreadSettingsJob;
use App\Jobs\Threads\StartRepositoryTurnJob;
use App\Models\ActionRun;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskLog;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteRead;
use App\Services\Stacks\ResearchChildRunner;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\SettingsStopInspector;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    freezeTestClock();
    $this->repository = Repository::factory()->create(['slug' => 'acme/storefront', 'github_full_name' => 'acme/storefront', 'default_branch' => 'main']);
    $this->dana = User::factory()->create(['name' => 'Dana Scully', 'github_id' => 701]);
    $this->thread = Thread::factory()->create([
        'repo' => 'acme/storefront', 'owner_user_id' => $this->dana->id, 'branch' => 'yak/fix-cart',
        'sandbox_container' => 'yak-thread-1', 'sandbox_state' => 'running', 'runner_state' => RunnerState::Idle,
        'settings_changed_at' => now(), 'settings_baseline' => ['project' => 'absent'],
        'settings_stop' => ['file' => '/workspace/.claude/settings.json', 'content' => '{"permissions":{"allow":["Bash(curl:*)"]}}', 'isAbsent' => false, 'isTooLarge' => false, 'toolUseId' => 'toolu_settings', 'threadId' => 0, 'at' => now()->toIso8601String(), 'inspection' => null],
    ]);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->dana), 'write');
});

function holdRewriteResetGitHub(?string $default, ?string $branch, ?string $mergeBase = null): void
{
    $mergeBase ??= $default;
    configureFakeGitHubApp();
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/storefront/branches/main' => Http::response(['commit' => ['sha' => str_repeat('a', 40)]]),
        'api.github.com/repos/acme/storefront/branches/yak%2Ffix-cart' => Http::response(['commit' => ['sha' => str_repeat('b', 40)]]),
        'api.github.com/repos/acme/storefront/commits*' => Http::response([['sha' => str_repeat('c', 40), 'commit' => ['message' => 'Allow curl in CI', 'author' => ['name' => 'Yak', 'date' => '2026-12-21T09:40:00Z']]]]),
        'api.github.com/repos/acme/storefront/compare/*' => Http::response(['status' => 'diverged', 'merge_base_commit' => ['sha' => str_repeat('d', 40)]]),
        'api.github.com/repos/acme/storefront/contents/*' => function ($request) use ($default, $branch, $mergeBase) {
            $content = match (true) {
                str_contains($request->url(), str_repeat('a', 40)) => $default,
                str_contains($request->url(), str_repeat('d', 40)) => $mergeBase,
                default => $branch,
            };

            return $content === null ? Http::response(['message' => 'Not Found'], 404) : Http::response($content);
        },
    ]);
}

function holdRewriteReset(Thread $thread, User $by): ActionRun
{
    $run = ActionRuns::start($thread, ThreadSettingsResetController::KIND, $by);
    (new ResetThreadSettingsJob($run->id, $thread->id, $by->id))->handle();

    return $run->refresh();
}

it('queues the reset for a person who may answer held steps, without asking GitHub in the request', function () {
    Queue::fake();
    Http::preventStrayRequests();

    $this->actingAs($this->dana)->post(route('threads.settings.reset', $this->thread))->assertRedirect();

    Queue::assertPushed(ResetThreadSettingsJob::class);
    expect(ActionRun::query()->where('kind', 'settings.reset')->sole()->status)->toBe('pending');
});

it('refuses the reset to a person who may not answer held steps', function () {
    Queue::fake();
    $reader = User::factory()->create(['github_id' => 702]);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $reader), 'read');

    $this->actingAs($reader)->post(route('threads.settings.reset', $this->thread))->assertForbidden();

    Queue::assertNothingPushed();
});

it('shows Reset settings only to people who may answer, and only while the thread is stopped', function () {
    $reader = User::factory()->create(['github_id' => 702]);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $reader), 'read');

    $this->actingAs($this->dana)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->where('settingsStop.canReset', true)->where('settingsStop.ownerThread', null));
    $this->actingAs($reader)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->where('settingsStop.canReset', false)->where('settingsStop.answerers.0.name', 'Dana Scully'));

    $this->thread->forceFill(['settings_changed_at' => null])->save();
    $this->actingAs($this->dana)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->where('settingsStop', null));
});

it('puts an edited working tree back to the default branch and lets the thread run again in a fresh session', function () {
    holdRewriteResetGitHub('{"permissions":{}}', '{"permissions":{}}');
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/storefront']);
    $hold = StepHold::factory()->create(['thread_id' => $this->thread->id]);

    $run = holdRewriteReset($this->thread, $this->dana);

    $restore = collect(app(SandboxManager::class)->calls)->firstWhere('operation', 'exec')['arguments'];
    $thread = $this->thread->fresh();

    expect($run->status)->toBe('done')
        ->and($restore['command'][4])->toBe('write')
        ->and($restore['command'][5])->toBe('/workspace')
        ->and($restore['stdin'])->toBe('{"permissions":{}}')
        ->and($thread->settings_changed_at)->toBeNull()
        ->and($thread->settings_baseline)->toBe(['project' => hash('sha256', '{"permissions":{}}')])
        ->and($thread->fresh_session_pending)->toBeTrue()
        ->and($thread->settings_stop)->toBeNull()
        ->and($thread->settings_baseline_content)->toBe('{"permissions":{}}')
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->sole()->payload['kind'])->toBe('settings.reset')
        ->and(StepHold::isOpenIn($thread->id))->toBeFalse()
        ->and($hold->refresh()->answer)->not->toBeNull()
        ->and(collect(app(BrokerStreams::class)->commands('threads:' . $thread->id))->pluck('type'))->toContain('kill')
        ->and(TaskLog::query()->where('yak_task_id', $task->id)->pluck('message'))->toContain('Settings reset by Dana Scully');
});

it('removes the settings file when the default branch has none', function () {
    holdRewriteResetGitHub(null, null);

    holdRewriteReset($this->thread, $this->dana);

    expect(collect(app(SandboxManager::class)->calls)->firstWhere('operation', 'exec')['arguments']['command'][4])->toBe('remove')
        ->and($this->thread->fresh()->settings_changed_at)->toBeNull();
});

it('leaves the working tree alone and keeps the thread stopped when the branch commits its own settings file', function () {
    holdRewriteResetGitHub('{"permissions":{}}', '{"permissions":{"allow":["Bash"]}}');

    $run = holdRewriteReset($this->thread, $this->dana);

    expect($run->status)->toBe('failed')
        ->and($run->message)->toBe('This branch changes .claude/settings.json. Merge or drop that change first.')
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toBeEmpty()
        ->and($this->thread->fresh()->settings_changed_at)->not->toBeNull()
        ->and($this->thread->fresh()->settings_stop['inspection'])->toBe(['variant' => 'branch', 'changedInCommit' => ['sha' => str_repeat('c', 40), 'message' => 'Allow curl in CI', 'branch' => 'yak/fix-cart', 'url' => 'https://github.com/acme/storefront/commit/' . str_repeat('c', 40)], 'mainChangedIn' => null]);
});

/**
 * The branch endpoint answers with the given status; the contents of the default branch are an empty object.
 */
function holdRewriteBranchAnswers(int $status): void
{
    configureFakeGitHubApp();
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/storefront/branches/main' => Http::response(['commit' => ['sha' => str_repeat('a', 40)]]),
        'api.github.com/repos/acme/storefront/branches/yak%2Ffix-cart' => Http::response(['message' => $status === 404 ? 'Branch not found' : 'Server Error'], $status),
        'api.github.com/repos/acme/storefront/contents/*' => Http::response('{}'),
    ]);
}

it('restores the working tree when GitHub says the branch is not there', function () {
    holdRewriteBranchAnswers(404);

    $run = holdRewriteReset($this->thread, $this->dana);

    expect($run->status)->toBe('done')
        ->and(collect(app(SandboxManager::class)->calls)->firstWhere('operation', 'exec')['arguments']['stdin'])->toBe('{}')
        ->and($this->thread->fresh()->settings_changed_at)->toBeNull();
});

it('changes nothing and keeps the thread stopped when GitHub does not answer for the branch', function (int $status) {
    holdRewriteBranchAnswers($status);

    $run = holdRewriteReset($this->thread, $this->dana);
    $thread = $this->thread->fresh();

    expect($run->status)->toBe('failed')
        ->and($run->message)->toBe('Couldn’t check the branch on GitHub. Nothing was changed.')
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toBeEmpty()
        ->and($thread->settings_changed_at)->not->toBeNull()
        ->and($thread->settings_baseline)->toBe(['project' => 'absent'])
        ->and($thread->fresh_session_pending)->toBeFalse();
})->with([500, 502, 403]);

it('changes nothing when the request for the branch times out', function () {
    configureFakeGitHubApp();
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/storefront/branches/main' => Http::response(['commit' => ['sha' => str_repeat('a', 40)]]),
        'api.github.com/repos/acme/storefront/branches/yak%2Ffix-cart' => fn () => throw new ConnectionException('timed out'),
        'api.github.com/repos/acme/storefront/contents/*' => Http::response('{}'),
    ]);

    $run = holdRewriteReset($this->thread, $this->dana);

    expect($run->message)->toBe('Couldn’t check the branch on GitHub. Nothing was changed.')
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toBeEmpty()
        ->and($this->thread->fresh()->settings_changed_at)->not->toBeNull();
});

function holdRewriteSandboxChild(Thread $parent): Thread
{
    return Thread::factory()->child($parent)->create([
        'kind' => ThreadKind::Research, 'repo' => $parent->repo, 'owner_user_id' => $parent->owner_user_id,
        'sandbox_container' => $parent->sandbox_container, 'sandbox_state' => 'running', 'runner_state' => RunnerState::Idle,
        'settings_changed_at' => now(), 'claude_config_dir' => '/home/yak/.claude-research',
    ]);
}

it('refuses the reset on a thread in its parent sandbox and points to the parent instead', function () {
    Queue::fake();
    $this->thread->forceFill(['title' => 'Fix the cart'])->save();
    $child = holdRewriteSandboxChild($this->thread);

    $this->actingAs($this->dana)->post(route('threads.settings.reset', $child))->assertForbidden();
    $this->actingAs($this->dana)->get(route('threads.show', $child))->assertInertia(fn ($page) => $page->where('settingsStop.canReset', false)->where('settingsStop.resetBlockedReason', 'shared_sandbox')->where('settingsStop.ownerThread.title', 'Fix the cart'));

    $run = holdRewriteReset($child, $this->dana);

    Queue::assertNothingPushed();
    expect($run->status)->toBe('failed')
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toBeEmpty()
        ->and($child->fresh()->settings_changed_at)->not->toBeNull();
});

it('resets the owner and every thread in its sandbox: fresh sessions, ended holds and killed runners first', function () {
    holdRewriteResetGitHub(null, null);
    $child = holdRewriteSandboxChild($this->thread);
    $childHold = StepHold::factory()->create(['thread_id' => $child->id]);

    $run = holdRewriteReset($this->thread, $this->dana);

    $restore = collect(app(SandboxManager::class)->calls)->firstWhere('operation', 'exec')['arguments']['command'];

    expect($run->status)->toBe('done')
        ->and($restore)->toContain('/home/yak/.claude-research/settings.json')
        ->and($child->fresh()->fresh_session_pending)->toBeTrue()
        ->and($child->fresh()->settings_changed_at)->toBeNull()
        ->and($this->thread->fresh()->settings_changed_at)->toBeNull()
        ->and($childHold->refresh()->answer)->not->toBeNull()
        ->and(collect(app(BrokerStreams::class)->commands('threads:' . $child->id))->pluck('type'))->toContain('kill');
});

it('changes nothing when the person may no longer answer by the time the job runs', function () {
    holdRewriteResetGitHub(null, null);
    $run = ActionRuns::start($this->thread, ThreadSettingsResetController::KIND, $this->dana);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->dana), 'read');

    (new ResetThreadSettingsJob($run->id, $this->thread->id, $this->dana->id))->handle();

    expect($run->refresh()->status)->toBe('failed')
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toBeEmpty()
        ->and($this->thread->fresh()->settings_changed_at)->not->toBeNull();
});

it('resets a thread whose branch is only behind the default branch, also with main merged into the checkout', function (string $checkout, string $variant) {
    holdRewriteResetGitHub('{"env":{"A":"new"}}', '{"env":{"A":"old"}}', '{"env":{"A":"old"}}');
    $this->thread->forceFill(['settings_baseline' => ['project' => hash('sha256', '{"env":{"A":"old"}}')], 'settings_stop' => [...$this->thread->settings_stop, 'content' => $checkout]])->save();
    (new InspectSettingsStopJob($this->thread->id))->handle(app(SettingsStopInspector::class));

    $this->actingAs($this->dana)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->where('settingsStop.variant', $variant)->where('settingsStop.canReset', true));

    expect(holdRewriteReset($this->thread, $this->dana)->status)->toBe('done')
        ->and(collect(app(SandboxManager::class)->calls)->firstWhere('operation', 'exec')['arguments']['stdin'])->toBe('{"env":{"A":"new"}}')
        ->and($this->thread->fresh()->settings_changed_at)->toBeNull();
})->with([
    'behind' => ['{"env":{"A":"claude"}}', 'self'],
    'main merged into the checkout' => ['{"env":{"A":"new"}}', 'main'],
]);

it('refuses a branch that is behind and also commits a change', function () {
    holdRewriteResetGitHub('{"env":{"A":"new"}}', '{"env":{"A":"branch"}}', '{"env":{"A":"old"}}');

    expect(holdRewriteReset($this->thread, $this->dana)->message)->toBe('This branch changes .claude/settings.json. Merge or drop that change first.')
        ->and($this->thread->fresh()->settings_changed_at)->not->toBeNull();
});

it('changes nothing when GitHub does not name where the branch started', function () {
    configureFakeGitHubApp();
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/storefront/branches/*' => fn ($request) => Http::response(['commit' => ['sha' => str_repeat(str_ends_with($request->url(), '/main') ? 'a' : 'b', 40)]]),
        'api.github.com/repos/acme/storefront/compare/*' => Http::response(['message' => 'Server Error'], 500),
        'api.github.com/repos/acme/storefront/contents/*' => fn ($request) => Http::response(str_contains($request->url(), str_repeat('a', 40)) ? '{}' : '{"env":{}}'),
    ]);

    expect(holdRewriteReset($this->thread, $this->dana)->message)->toBe('Couldn’t check the branch on GitHub. Nothing was changed.')
        ->and($this->thread->fresh()->settings_changed_at)->not->toBeNull();
});

it('removes the managed settings as root', function () {
    holdRewriteResetGitHub('{}', '{}');

    holdRewriteReset($this->thread, $this->dana);

    expect(collect(app(SandboxManager::class)->calls)->firstWhere('operation', 'exec')['arguments']['command'][2])->toContain('sudo -n rm -rf /etc/claude-code/managed-settings.json /etc/claude-code/managed-settings.d');
});

it('counts a reset that wakes a sandbox as working for as long as its job may run', function () {
    $run = ActionRuns::start($this->thread, ThreadSettingsResetController::KIND, $this->dana);

    $this->travel(5)->minutes();
    expect($run->refresh()->isStale())->toBeFalse();
    $this->travel(6)->minutes();
    expect($run->isStale())->toBeTrue();
});

it('reads who may answer a stop without a held step, and then offers the reset', function () {
    Queue::fake();
    Cache::flush();
    configureFakeGitHubApp();
    Http::preventStrayRequests();

    $this->actingAs($this->dana)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page
        ->where('settingsStop.canReset', false)->where('settingsStop.isCheckingAccess', true)->where('settingsStop.answerers', []));
    Queue::assertPushed(RefreshRemoteReadJob::class);

    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->dana), 'write');
    $this->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->where('settingsStop.canReset', true)->where('settingsStop.isCheckingAccess', false));
});

it('lets the people of a private thread reset where none of them can write', function () {
    Queue::fake();
    Cache::flush();
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private])->save();
    // A step answered while its rule was still open says nothing about who may reset now.
    StepHold::factory()->create(['thread_id' => $this->thread->id, 'answer' => StepHoldAnswer::DontAllow, 'answered_at' => now(), 'answerable_by' => HoldAnswerers::PENDING]);

    $this->actingAs($this->dana)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->where('settingsStop.isCheckingAccess', true));
    Queue::assertPushed(RefreshHoldAnswerersJob::class, fn (RefreshHoldAnswerersJob $job): bool => $job->threadId === $this->thread->id);

    $access = Mockery::mock(GitHubWriteAccess::class);
    $access->shouldReceive('refresh')->andReturnUsing(fn (Repository $repository, User $person) => RemoteRead::put(GitHubWriteAccess::readKey($repository, $person), 'read'));
    (new RefreshHoldAnswerersJob($this->thread->id))->handle($access);

    $this->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->where('settingsStop.canReset', true));
    $this->post(route('threads.settings.reset', $this->thread))->assertRedirect();
    Queue::assertPushed(ResetThreadSettingsJob::class);
});

it('keeps the access of stopped threads fresh on the schedule', function () {
    Queue::fake();
    Thread::factory()->create(['repo' => 'acme/storefront', 'owner_user_id' => $this->dana->id]);

    RefreshHoldAnswerersJob::dispatchForOpenHolds();

    Queue::assertPushed(RefreshHoldAnswerersJob::class, 1);
    Queue::assertPushed(RefreshHoldAnswerersJob::class, fn (RefreshHoldAnswerersJob $job): bool => $job->threadId === $this->thread->id);
});

it('puts back the file of a research sub-thread on the same repository too, in its own worktree', function () {
    holdRewriteResetGitHub('{}', '{}');
    $child = Thread::factory()->child($this->thread)->create(['kind' => ThreadKind::Research, 'name' => 'scout', 'sandbox_container' => 'yak-thread-1']);
    Thread::factory()->child($this->thread)->create(['kind' => ThreadKind::Research, 'repo' => 'acme/other', 'name' => 'elsewhere', 'sandbox_container' => 'yak-thread-1']);

    holdRewriteReset($this->thread, $this->dana);

    $command = collect(app(SandboxManager::class)->calls)->firstWhere('operation', 'exec')['arguments']['command'];
    expect(array_slice($command, 4, 4))->toBe(['write', '/workspace', ResearchChildRunner::worktreePath($child), '--']);
});

it('restores every checkout in the shell, a read-only one included, and skips one that is gone', function (string $mode) {
    $directory = sys_get_temp_dir() . '/yak-restore-' . bin2hex(random_bytes(6));
    mkdir("{$directory}/main/.claude", recursive: true);
    mkdir("{$directory}/worktree/.claude", recursive: true);
    foreach (['main', 'worktree'] as $checkout) {
        file_put_contents("{$directory}/{$checkout}/.claude/settings.json", 'changed');
        file_put_contents("{$directory}/{$checkout}/.claude/settings.local.json", 'changed');
    }
    file_put_contents("{$directory}/user.json", 'changed');
    Process::run(['chmod', '-R', 'a-w', "{$directory}/worktree"]);

    $result = Process::input('{"a":1}')->run(['sh', '-c', ResetThreadSettingsJob::RESTORE_SCRIPT, 'sh', $mode, "{$directory}/main", "{$directory}/gone", "{$directory}/worktree", '--', "{$directory}/user.json"]);

    expect($result->successful())->toBeTrue($result->errorOutput());
    foreach (['main', 'worktree'] as $checkout) {
        expect(@file_get_contents("{$directory}/{$checkout}/.claude/settings.json"))->toBe($mode === 'write' ? '{"a":1}' : false)
            ->and(file_exists("{$directory}/{$checkout}/.claude/settings.local.json"))->toBeFalse();
    }
    expect(file_exists("{$directory}/user.json"))->toBeFalse()->and(file_exists("{$directory}/gone"))->toBeFalse();
    Process::run(['rm', '-rf', $directory]);
})->with(['write', 'remove']);

it('goes on with what waited behind the held steps once the settings are reset', function () {
    Queue::fake([StartRepositoryTurnJob::class]);
    holdRewriteResetGitHub('{}', '{}');
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/storefront']);
    StepHold::factory()->create(['thread_id' => $this->thread->id]);
    $parked = app(ThreadTurns::class)->queueHeldStart($this->thread, new StartRepositoryTurnJob(1, 'Rename the field.'), 'Comment on acme/storefront#12');

    holdRewriteReset($this->thread, $this->dana);

    expect(PendingSteeringMessage::query()->whereKey($parked->id)->exists())->toBeFalse();
    Queue::assertPushed(StartRepositoryTurnJob::class, 1);
});

it('queues no reset for a thread the settings check did not stop', function () {
    Queue::fake();
    $this->thread->forceFill(['settings_changed_at' => null])->save();

    $this->actingAs($this->dana)->post(route('threads.settings.reset', $this->thread))->assertSessionHas('error', 'The settings of this thread need no reset.');

    Queue::assertNothingPushed();
});

it('keeps the thread stopped when the files cannot be put back', function (Closure $break, string $message) {
    holdRewriteResetGitHub('{}', '{}');
    $break();

    expect(holdRewriteReset($this->thread, $this->dana)->message)->toBe($message)
        ->and($this->thread->fresh()->settings_changed_at)->not->toBeNull()
        ->and($this->thread->fresh()->settings_baseline)->toBe(['project' => 'absent']);
})->with([
    'the restore fails' => [fn () => app(SandboxManager::class)->queueExecResult(new FakeProcessResult(exitCode: 1)), 'The settings files could not be put back. Try again.'],
    'the sandbox still starts' => [fn () => test()->mock(ThreadSandbox::class)->shouldReceive('ensureAwake')->andReturn(SandboxWake::wakingElsewhere()), 'The sandbox is starting. Try again in a moment.'],
]);
