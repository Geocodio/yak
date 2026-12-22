<?php

use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\RunnerState;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Models\Artifact;
use App\Models\ArtifactVersion;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\SandboxRestorer;
use App\Services\Threads\ThreadArtifacts;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeSessionFileSync;
use Tests\Support\ShellSandboxManager;

beforeEach(function () {
    Storage::fake('artifacts');
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->sandbox = new ShellSandboxManager;
    app()->instance(SandboxManager::class, $this->sandbox);
    $this->workspace = sys_get_temp_dir() . '/yak-shared-' . uniqid();
    $this->shared = "{$this->workspace}/.yak-artifacts/shared";
});

afterEach(fn () => File::deleteDirectory($this->workspace));

function threadInWorkspace(string $workspace, array $attributes = []): Thread
{
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running, 'runner_state' => RunnerState::None, ...$attributes]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'sandbox_path' => $workspace]);

    return $thread;
}

function storedSharedFile(YakTask $task, string $name, string $content, array $attributes = []): Artifact
{
    Storage::disk('artifacts')->put("{$task->id}/shared/{$name}", $content);

    return Artifact::factory()->create([
        'yak_task_id' => $task->id,
        'type' => 'file',
        'role' => Artifact::SHARED_ROLE,
        'filename' => $name,
        'disk_path' => "{$task->id}/shared/{$name}",
        'size_bytes' => strlen($content),
        'content_hash' => md5($content),
        ...$attributes,
    ]);
}

/** Removes the sandbox as the sweep does, files and all, then rebuilds it. */
function rebuild(Thread $thread, string $workspace): bool
{
    File::deleteDirectory($workspace);
    app(SandboxManager::class)->destroy($thread);
    $thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);

    return app(SandboxRestorer::class)->restore($thread->fresh());
}

function environmentNote(ShellSandboxManager $sandbox): string
{
    return collect($sandbox->calls)->pluck('arguments.stdin')->filter(fn (?string $stdin): bool => str_starts_with((string) $stdin, '## '))->last() ?? '';
}

test('a rebuilt sandbox holds the newest version of every shared file, and collecting it again records nothing', function (string $repo) {
    $thread = threadInWorkspace($this->workspace, ['repo' => $repo]);
    YakTask::factory()->create(['thread_id' => $thread->id]);
    File::ensureDirectoryExists($this->shared);
    File::put("{$this->shared}/report.html", '<p>first</p>');
    File::put("{$this->shared}/résumé notes.csv", "a,b\n");
    app(ThreadArtifacts::class)->collect($thread);
    File::put("{$this->shared}/report.html", '<p>second</p>');
    app(ThreadArtifacts::class)->collect($thread);
    $files = Artifact::query()->shared()->orderBy('id')->get()->toArray();
    $versions = ArtifactVersion::query()->count();

    expect(rebuild($thread, $this->workspace))->toBeTrue()
        ->and(File::get("{$this->shared}/report.html"))->toBe('<p>second</p>')
        ->and(File::get("{$this->shared}/résumé notes.csv"))->toBe("a,b\n")
        ->and(is_writable("{$this->shared}/report.html"))->toBeTrue()
        ->and(environmentNote($this->sandbox))->toContain('Put your earlier shared files back in .yak-artifacts/shared/')
        ->not->toContain('Could not put back');

    app(ThreadArtifacts::class)->collect($thread->fresh());

    expect(Artifact::query()->shared()->orderBy('id')->get()->toArray())->toBe($files)
        ->and(ArtifactVersion::query()->count())->toBe($versions)
        ->and($versions)->toBe(1);
})->with(['a thread with a repository' => 'acme/app', 'a thread without one' => Repository::WORKSPACE_SLUG]);

test('of two tasks with the same file name, the newest save wins', function (bool $olderTaskSavedLast) {
    $thread = threadInWorkspace($this->workspace);
    [$older, $newer] = YakTask::factory()->count(2)->create(['thread_id' => $thread->id]);
    $first = storedSharedFile($older, 'report.html', 'from the older task', ['created_at' => now()->subHours(3)]);
    storedSharedFile($newer, 'report.html', 'from the newer task', ['created_at' => now()->subHours(2)]);

    if ($olderTaskSavedLast) {
        $first->versions()->create(['version' => 2, 'content_hash' => 'x', 'size_bytes' => 1, 'created_at' => now()->subHour()]);
    }

    rebuild($thread, $this->workspace);

    expect(File::get("{$this->shared}/report.html"))->toBe($olderTaskSavedLast ? 'from the older task' : 'from the newer task');
})->with(['the newer task' => false, 'the older task, saved again later' => true]);

test('a file that cannot be put back is named to the agent and does not block the restore', function () {
    config(['yak.threads.artifact_pull_max_bytes' => 100]);
    $thread = threadInWorkspace($this->workspace);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    storedSharedFile($task, 'gone.html', 'x');
    Storage::disk('artifacts')->delete("{$task->id}/shared/gone.html");
    storedSharedFile($task, 'huge.bin', str_repeat('x', 101));
    storedSharedFile($task, 'broken.txt', 'broken');
    storedSharedFile($task, 'kept.txt', 'kept');
    $this->sandbox->failWhen('broken.txt');

    expect(rebuild($thread, $this->workspace))->toBeTrue()
        ->and(File::get("{$this->shared}/kept.txt"))->toBe('kept')
        ->and(File::files($this->shared))->toHaveCount(1)
        ->and($thread->fresh()->blocked_reason)->toBeNull()
        ->and($thread->restoreSteps()->where('step', RestoreStepName::RestoreSessionFiles)->sole()->status)->toBe(RestoreStepStatus::Succeeded)
        ->and(environmentNote($this->sandbox))->toContain('Could not put back these shared files: broken.txt, huge.bin, gone.html');
});

test('the files put back leave room, so the next collection still takes a new file', function () {
    config(['yak.threads.artifact_pull_max_bytes' => 100_000]);
    $thread = threadInWorkspace($this->workspace);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    storedSharedFile($task, 'oldest.txt', str_repeat('a', 10_000), ['created_at' => now()->subHours(3)]);
    storedSharedFile($task, 'middle.txt', str_repeat('b', 30_000), ['created_at' => now()->subHours(2)]);
    storedSharedFile($task, 'newest.txt', str_repeat('c', 30_000), ['created_at' => now()->subHour()]);

    rebuild($thread, $this->workspace);
    File::put("{$this->shared}/fresh.txt", str_repeat('d', 40_000));
    app(ThreadArtifacts::class)->collect($thread->fresh());

    expect(Artifact::query()->shared()->pluck('filename')->all())->toContain('fresh.txt')
        ->and(File::exists("{$this->shared}/newest.txt"))->toBeTrue()
        ->and(File::exists("{$this->shared}/oldest.txt"))->toBeTrue()
        ->and(File::exists("{$this->shared}/middle.txt"))->toBeFalse()
        ->and(environmentNote($this->sandbox))->toContain('Could not put back these shared files: middle.txt');
});

test('a sub-thread in the sandbox of its parent is left alone', function () {
    $parent = threadInWorkspace($this->workspace);
    $parent->update(['sandbox_container' => 'yak-thread-parent']);
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => 'yak-thread-parent', 'sandbox_state' => ThreadSandboxState::None]);
    storedSharedFile(YakTask::factory()->create(['thread_id' => $child->id]), 'child.txt', 'child');
    expect($child->sharesParentSandbox())->toBeTrue();

    app(SandboxRestorer::class)->restore($child);

    expect(File::exists($this->shared))->toBeFalse()
        ->and(environmentNote($this->sandbox))->not->toContain('shared files');
});
