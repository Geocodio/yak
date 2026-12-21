<?php

use App\Enums\RunnerState;
use App\Enums\ThreadKind;
use App\Http\Controllers\Threads\ThreadSettingsResetController;
use App\Jobs\Threads\ResetThreadSettingsJob;
use App\Models\ActionRun;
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
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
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

function settingsResetGitHub(?string $default, ?string $branch): void
{
    configureFakeGitHubApp();
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/storefront/branches/main' => Http::response(['commit' => ['sha' => str_repeat('a', 40)]]),
        'api.github.com/repos/acme/storefront/branches/yak%2Ffix-cart' => Http::response(['commit' => ['sha' => str_repeat('b', 40)]]),
        'api.github.com/repos/acme/storefront/commits*' => Http::response([['sha' => str_repeat('c', 40), 'commit' => ['message' => 'Allow curl in CI', 'author' => ['name' => 'Yak', 'date' => '2026-12-21T09:40:00Z']]]]),
        'api.github.com/repos/acme/storefront/contents/*' => function ($request) use ($default, $branch) {
            $content = str_contains($request->url(), str_repeat('a', 40)) ? $default : $branch;

            return $content === null ? Http::response(['message' => 'Not Found'], 404) : Http::response($content);
        },
    ]);
}

function runSettingsReset(Thread $thread, User $by): ActionRun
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
    settingsResetGitHub('{"permissions":{}}', '{"permissions":{}}');
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/storefront']);
    $hold = StepHold::factory()->create(['thread_id' => $this->thread->id]);

    $run = runSettingsReset($this->thread, $this->dana);

    $restore = collect(app(SandboxManager::class)->calls)->firstWhere('operation', 'exec')['arguments'];
    $thread = $this->thread->fresh();

    expect($run->status)->toBe('done')
        ->and($restore['command'][4])->toBe('/workspace/.claude')
        ->and($restore['command'][5])->toBe('write')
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
    settingsResetGitHub(null, null);

    runSettingsReset($this->thread, $this->dana);

    expect(collect(app(SandboxManager::class)->calls)->firstWhere('operation', 'exec')['arguments']['command'][5])->toBe('remove')
        ->and($this->thread->fresh()->settings_changed_at)->toBeNull();
});

it('leaves the working tree alone and keeps the thread stopped when the branch commits its own settings file', function () {
    settingsResetGitHub('{"permissions":{}}', '{"permissions":{"allow":["Bash"]}}');

    $run = runSettingsReset($this->thread, $this->dana);

    expect($run->status)->toBe('failed')
        ->and($run->message)->toBe('This branch changes .claude/settings.json. Merge or drop that change first.')
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toBeEmpty()
        ->and($this->thread->fresh()->settings_changed_at)->not->toBeNull()
        ->and($this->thread->fresh()->settings_stop['inspection'])->toBe(['variant' => 'branch', 'changedInCommit' => ['sha' => str_repeat('c', 40), 'message' => 'Allow curl in CI', 'branch' => 'yak/fix-cart', 'url' => 'https://github.com/acme/storefront/commit/' . str_repeat('c', 40)], 'mainChangedIn' => null]);
});

/**
 * The branch endpoint answers with the given status; the contents of the default branch are an empty object.
 */
function settingsResetBranchAnswers(int $status): void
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
    settingsResetBranchAnswers(404);

    $run = runSettingsReset($this->thread, $this->dana);

    expect($run->status)->toBe('done')
        ->and(collect(app(SandboxManager::class)->calls)->firstWhere('operation', 'exec')['arguments']['stdin'])->toBe('{}')
        ->and($this->thread->fresh()->settings_changed_at)->toBeNull();
});

it('changes nothing and keeps the thread stopped when GitHub does not answer for the branch', function (int $status) {
    settingsResetBranchAnswers($status);

    $run = runSettingsReset($this->thread, $this->dana);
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

    $run = runSettingsReset($this->thread, $this->dana);

    expect($run->message)->toBe('Couldn’t check the branch on GitHub. Nothing was changed.')
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toBeEmpty()
        ->and($this->thread->fresh()->settings_changed_at)->not->toBeNull();
});

function researchChildInSandbox(Thread $parent): Thread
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
    $child = researchChildInSandbox($this->thread);

    $this->actingAs($this->dana)->post(route('threads.settings.reset', $child))->assertForbidden();
    $this->actingAs($this->dana)->get(route('threads.show', $child))->assertInertia(fn ($page) => $page->where('settingsStop.canReset', false)->where('settingsStop.resetBlockedReason', 'shared_sandbox')->where('settingsStop.ownerThread.title', 'Fix the cart'));

    $run = runSettingsReset($child, $this->dana);

    Queue::assertNothingPushed();
    expect($run->status)->toBe('failed')
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toBeEmpty()
        ->and($child->fresh()->settings_changed_at)->not->toBeNull();
});

it('resets the owner and every thread in its sandbox: fresh sessions, ended holds and killed runners first', function () {
    settingsResetGitHub(null, null);
    $child = researchChildInSandbox($this->thread);
    $childHold = StepHold::factory()->create(['thread_id' => $child->id]);

    $run = runSettingsReset($this->thread, $this->dana);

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
    settingsResetGitHub(null, null);
    $run = ActionRuns::start($this->thread, ThreadSettingsResetController::KIND, $this->dana);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->dana), 'read');

    (new ResetThreadSettingsJob($run->id, $this->thread->id, $this->dana->id))->handle();

    expect($run->refresh()->status)->toBe('failed')
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toBeEmpty()
        ->and($this->thread->fresh()->settings_changed_at)->not->toBeNull();
});
