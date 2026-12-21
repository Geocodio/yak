<?php

use App\Enums\RunnerState;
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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->repository = Repository::factory()->create(['slug' => 'acme/storefront', 'github_full_name' => 'acme/storefront', 'default_branch' => 'main']);
    $this->dana = User::factory()->create(['name' => 'Dana Scully', 'github_id' => 701]);
    $this->thread = Thread::factory()->create([
        'repo' => 'acme/storefront', 'owner_user_id' => $this->dana->id, 'branch' => 'yak/fix-cart',
        'sandbox_container' => 'yak-thread-1', 'sandbox_state' => 'running', 'runner_state' => RunnerState::Idle,
        'settings_changed_at' => now(), 'settings_baseline' => ['project' => 'absent'],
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

    $this->actingAs($this->dana)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->where('settingsStop', ['canReset' => true]));
    $this->actingAs($reader)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->where('settingsStop', ['canReset' => false]));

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
        ->and(ThreadEvent::query()->where('thread_id', $this->thread->id)->where('type', 'auto_mode.off')->sole()->payload['setting'])->toBe('This branch changes .claude/settings.json');
});
