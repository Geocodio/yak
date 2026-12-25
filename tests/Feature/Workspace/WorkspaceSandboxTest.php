<?php

use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\RunnerState;
use App\Enums\ThreadSandboxState;
use App\Jobs\Middleware\EnsureRepoReady;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Repos\RepositoryTemplateDrift;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\SandboxRestorer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeSessionFileSync;

function workspaceThread(array $attributes = []): Thread
{
    Repository::workspace();

    return Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG, 'branch' => null, ...$attributes]);
}

it('its sandbox comes from the base template with an empty git folder', function () {
    Process::fake(['*' => Process::result()]);
    $thread = workspaceThread();

    $manager = new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class));
    $manager->create($thread);
    $manager->start($thread);

    Process::assertRan(fn ($p) => is_array($p->command) && $p->command[0] === 'incus' && $p->command[1] === 'copy' && $p->command[2] === config('yak.sandbox.base_template', 'yak-base') && $p->command[3] === "yak-thread-{$thread->id}");
    Process::assertRan(fn ($p) => is_array($p->command) && in_array('mkdir -p "$1" && chown 1001 "$1"', $p->command, true));
    Process::assertRan(fn ($p) => is_array($p->command) && array_slice($p->command, -3) === ['git', 'init', '--quiet']);
});

it('a repository thread gets no empty git folder', function () {
    Process::fake(['*' => Process::result()]);
    $thread = Thread::factory()->create();

    (new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class)))->start($thread);

    Process::assertNotRan(fn ($p) => is_array($p->command) && in_array('init', $p->command, true));
});

it('never waits for a template, a setup task or a snapshot', function () {
    $repository = Repository::workspace();
    $repository->forceFill(['sandbox_snapshot' => null, 'setup_status' => 'pending'])->save();

    expect(app(RepositoryTemplateDrift::class)->mustWait($repository))->toBeFalse();

    $task = YakTask::factory()->create(['repo' => Repository::WORKSPACE_SLUG, 'thread_id' => workspaceThread()->id]);
    $job = new class($task)
    {
        public bool $ran = false;

        public function __construct(public YakTask $task) {}
    };

    (new EnsureRepoReady)->handle($job, function ($job): void {
        $job->ran = true;
    });

    expect($job->ran)->toBeTrue()
        ->and(Repository::workspace()->setup_status)->toBe('pending');
});

it('branch, push, pull request, preview, dataset and GitHub token steps are skipped', function () {
    Http::fake();
    config()->set('yak.channels.github.installation_id', 123);
    $sandbox = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $thread = workspaceThread(['sandbox_state' => ThreadSandboxState::Destroyed, 'runner_state' => RunnerState::None]);

    app(ThreadGitHubCredentials::class)->install($thread);

    expect(collect($sandbox->calls)->where('operation', 'exec')->all())->toBe([]);
    Http::assertNothingSent();

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue();

    $steps = $thread->restoreSteps()->get()->mapWithKeys(fn ($step) => [$step->step->value => $step->status])->all();
    expect($steps[RestoreStepName::CheckoutBranch->value])->toBe(RestoreStepStatus::Skipped)
        ->and($steps[RestoreStepName::SetUpExtraRepositories->value])->toBe(RestoreStepStatus::Skipped);
    Http::assertNothingSent();
});
