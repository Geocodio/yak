<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\ConnectionAccess;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Exceptions\SandboxServerUnreachable;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\AfterTurn\CollectTurnArtifactsJob;
use App\Jobs\Projects\DeliverProjectFilesJob;
use App\Models\ActionRun;
use App\Models\Artifact;
use App\Models\Connection;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\ProjectFileUse;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadEvent;
use App\Models\ThreadSecret;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Projects\ProjectFiles;
use App\Services\Projects\ProjectMoves;
use App\Services\Projects\ProjectSandbox;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\TurnFinisher;
use App\Services\Threads\YakToolRouter;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FilesystemSandboxManager;

beforeEach(function (): void {
    Storage::fake('artifacts');
    Queue::fake();
    $this->sandboxes = new class extends FilesystemSandboxManager
    {
        /** Also answers the list of the project folder and the copies into it. */
        public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
        {
            $shell = (string) end($command);

            if (preg_match('/^cat (\S+) 2>/', $shell, $matches) === 1) {
                return Process::result($this->disks[$thread->id][$matches[1]] ?? '');
            }

            if (preg_match('/ && cat > (\/\S+)$/', $shell, $matches) === 1) {
                $this->disks[$thread->id][$matches[1]] = (string) $stdin;
            }

            if (preg_match("/^rm -f -- '(.+)'$/", $shell, $matches) === 1) {
                unset($this->disks[$thread->id][$matches[1]]);
            }

            // No turn here leaves a folder of captures.
            if ($shell === "test -e '/workspace/.yak-artifacts'") {
                return Process::result(exitCode: 1);
            }

            // The archive of the files, as a real shell unpacks it.
            if (str_contains($shell, "base64 -d > '/home/yak/project/.yak-files.tar'")) {
                $archive = (string) tempnam(sys_get_temp_dir(), 'archive');
                file_put_contents($archive, base64_decode((string) $stdin));

                foreach (array_filter(explode("\n", (string) shell_exec('tar -tf ' . escapeshellarg($archive)))) as $name) {
                    $this->disks[$thread->id]['/home/yak/project/' . substr($name, 2)] = (string) shell_exec('tar -xOf ' . escapeshellarg($archive) . ' ' . escapeshellarg($name));
                }

                unlink($archive);
            }

            return parent::exec($thread, $command, $stdin, $env, $timeout);
        }
    };
    app()->instance(SandboxManager::class, $this->sandboxes);
    $this->project = Project::factory()->create(['name' => 'Help center']);
    $this->giver = projectThread($this->project, 'acme/app');
    $this->reader = projectThread($this->project, 'acme/app');
    $this->files = app(ProjectFiles::class);
});

function projectThread(Project $project, string $repo): Thread
{
    $thread = Thread::factory()->create(['project_id' => $project->id, 'repo' => $repo, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-test']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $repo]);

    return $thread;
}

/** A research sub-thread that runs in the sandbox of its parent, so both see one disk. */
function researchInSandboxOf(Thread $parent): Thread
{
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'repo' => $parent->repo, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => $parent->sandbox_container]);
    test()->sandboxes->disks[$parent->id] ??= [];
    test()->sandboxes->disks[$child->id] = &test()->sandboxes->disks[$parent->id];

    return $child;
}

/** The thread saves a file in its shared folder, and Yak has collected it. */
function sharedByThread(Thread $thread, string $name, string $text): Artifact
{
    $task = $thread->tasks()->firstOrFail();
    $path = "{$task->id}/shared/{$name}";
    Storage::disk('artifacts')->put($path, $text);

    return Artifact::query()->updateOrCreate(['yak_task_id' => $task->id, 'filename' => $name, 'role' => Artifact::SHARED_ROLE], ['type' => 'file', 'disk_path' => $path, 'size_bytes' => strlen($text)]);
}

function givesFile(Thread $thread, string $name): string
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', 'add_to_project', ['file' => $name]))->content;
}

function textOf(ProjectFile $file, int $version): string
{
    return (string) file_get_contents((string) ProjectFiles::pathOf($file, $version));
}

it('gives a file to the project, says so in the conversation, and follows its later versions', function (): void {
    sharedByThread($this->giver, 'plan.md', 'one');

    expect(givesFile($this->giver, 'plan.md'))->toContain('is a file of the project "Help center" now')
        ->and(givesFile($this->giver, 'plan.md'))->toContain('already');

    sharedByThread($this->giver, 'plan.md', 'two');
    $this->files->followThread($this->giver);
    $this->files->followThread($this->giver);

    $file = $this->project->files()->sole();
    expect($file->current_version)->toBe(2)
        ->and(textOf($file, 1))->toBe('one')
        ->and(textOf($file, 2))->toBe('two')
        ->and(ThreadEvent::query()->where('type', 'action')->orderBy('id')->get()->map(fn (ThreadEvent $event): string => $event->payload['kind'])->all())->toBe(['project.file-added', 'project.file-updated']);
});

it('explains a file it cannot take', function (?string $name, string $sentence): void {
    expect(givesFile($this->giver, (string) $name))->toContain($sentence);
})->with([['../secret', 'not a path'], ['missing.md', 'There is no missing.md']]);

it('keeps a file that can hold a key of the thread out of the project, and still takes the others', function (): void {
    sharedByThread($this->giver, 'env.md', 'no key yet');
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'env.md');
    givesFile($this->giver, 'plan.md');
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->giver->id, 'value' => 'hunter222!']);

    sharedByThread($this->giver, 'login.md', 'Log in with hunter222!');
    sharedByThread($this->giver, 'login.zip', "PK\x03\x04\0");
    sharedByThread($this->giver, 'login-hunter222!.md', 'no key in here');
    expect(givesFile($this->giver, 'login.md'))->toContain('holds a key')
        ->and(givesFile($this->giver, 'login.zip'))->toContain('cannot check it');
    expect(fn () => $this->files->give($this->giver, Artifact::query()->where('filename', 'login-hunter222!.md')->sole()))->toThrow(ThreadActionRefused::class, 'holds a key');

    sharedByThread($this->giver, 'env.md', 'KEY=hunter222!');
    sharedByThread($this->giver, 'plan.md', 'two');
    $this->files->followThread($this->giver);

    expect($this->project->files()->orderBy('id')->pluck('current_version', 'name')->all())->toBe(['env.md' => 1, 'plan.md' => 2]);
});

it('has nobody to share with outside a project', function (): void {
    $this->giver->update(['project_id' => null]);

    expect(givesFile($this->giver, 'plan.md'))->toContain('in no project');
});

it('keeps both versions when two threads change the same file at the same time', function (): void {
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    app(ProjectSandbox::class)->bringUpToDate($this->reader);

    sharedByThread($this->giver, 'plan.md', 'from the giver');
    $this->files->followThread($this->giver);
    sharedByThread($this->reader, 'plan.md', 'from the reader');

    expect(givesFile($this->reader, 'plan.md'))->toContain('The project keeps both: yours is "plan 2.md"');
    $files = $this->project->files()->get();
    expect($files->pluck('name')->all())->toBe(['plan.md', 'plan 2.md'])
        ->and(textOf($files[0], 2))->toBe('from the giver')
        ->and(textOf($files[1], 1))->toBe('from the reader')
        ->and($files[1]->kept_beside_file_id)->toBe($files[0]->id);
});

it('takes the next version from another thread that had the latest one', function (): void {
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    app(ProjectSandbox::class)->bringUpToDate($this->reader);
    sharedByThread($this->reader, 'plan.md', 'better');

    expect(givesFile($this->reader, 'plan.md'))->toContain('has your new version');

    // The giver changes its own older copy later, without a look at the version of the reader.
    sharedByThread($this->giver, 'plan.md', 'old line of work');
    $this->files->followThread($this->giver);

    expect($this->project->files()->pluck('current_version', 'name')->all())->toBe(['plan.md' => 2, 'plan 2.md' => 1]);
});

it('puts the files in the sandbox once, tells of a new version, and takes away what left the project', function (): void {
    $sandbox = app(ProjectSandbox::class);
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');

    expect($sandbox->bringUpToDate($this->reader))->toBeNull()
        ->and(count(array_filter($this->sandboxes->commands, fn (string $command): bool => str_starts_with($command, 'tar '))))->toBe(1);
    $this->sandboxes->commands = [];
    expect($sandbox->bringUpToDate($this->reader))->toBeNull()->and($this->sandboxes->commands)->toBe([]);

    sharedByThread($this->giver, 'plan.md', 'two');
    $this->files->followThread($this->giver);
    expect($sandbox->bringUpToDate($this->reader))->toContain('have a new version since you last had them')->toContain('plan.md')
        ->and(ProjectFileUse::query()->where('thread_id', $this->reader->id)->sole()->delivered_version)->toBe(2)
        ->and($sandbox->bringUpToDate($this->giver))->toBeNull();

    $this->files->remove($this->project->files()->sole());
    $sandbox->bringUpToDate($this->reader);
    expect(json_decode($this->sandboxes->disks[$this->reader->id]['/home/yak/project/.yak-versions.json'], true))->toBe([]);
});

it('puts all files in at once, and only the missing one fails', function (): void {
    foreach (['plan.md', 'second plan.md', 'gone.md'] as $name) {
        sharedByThread($this->giver, $name, "text of {$name}");
        givesFile($this->giver, $name);
    }

    Storage::disk('artifacts')->delete((string) $this->project->files()->where('name', 'gone.md')->sole()->versions()->sole()->path);
    $this->sandboxes->commands = [];

    expect(app(ProjectSandbox::class)->bringUpToDate($this->reader))->toContain('did not open this time')->toContain('gone.md')->not->toContain('plan.md')
        ->and($this->sandboxes->disks[$this->reader->id])->toMatchArray(['/home/yak/project/plan.md' => 'text of plan.md', '/home/yak/project/second plan.md' => 'text of second plan.md'])
        // The list, the archive, the unpacking and the new list, whatever the number of files.
        ->and(count($this->sandboxes->commands))->toBeLessThanOrEqual(4);
});

it('takes away what a failed unpacking left behind', function (): void {
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    $this->sandboxes->failures = ['tar --no-same-owner' => 'No space left on device'];

    expect(app(ProjectSandbox::class)->bringUpToDate($this->reader))->toContain('did not open this time')
        ->and($this->sandboxes->commands)->toContain("cd /home/yak/project && rm -f -- './plan.md'");
});

it('gives a sub-thread with its own sandbox the file of its main thread, without calling it new', function (): void {
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    $child = Thread::factory()->child($this->giver)->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-child']);

    expect(app(ProjectSandbox::class)->bringUpToDate($child))->toBeNull()
        ->and($this->sandboxes->disks[$child->id]['/home/yak/project/plan.md'])->toBe('one')
        ->and(app(ProjectSandbox::class)->bringUpToDate($this->giver))->toBeNull()
        ->and($this->sandboxes->disks[$this->giver->id]['/home/yak/project/plan.md'] ?? null)->toBeNull();
});

it('tells a sub-thread with its own sandbox of a new version, also when its main thread had it first', function (): void {
    $child = Thread::factory()->child($this->reader)->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-child']);
    $sandbox = app(ProjectSandbox::class);
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    $sandbox->bringUpToDate($this->reader);
    expect($sandbox->bringUpToDate($child))->toBeNull();

    sharedByThread($this->giver, 'plan.md', 'two');
    $this->files->followThread($this->giver);
    $late = Thread::factory()->child($this->reader)->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-late']);

    expect($sandbox->bringUpToDate($this->reader))->toContain('have a new version')
        ->and($sandbox->bringUpToDate($child))->toContain('have a new version')->toContain('plan.md')
        // It never had an older one.
        ->and($sandbox->bringUpToDate($late))->toBeNull();
});

it('takes the files of the old project away, also when the runner started again after the thread left', function (): void {
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    app(ProjectSandbox::class)->bringUpToDate($this->reader);
    app(ProjectMoves::class)->move($this->reader, null, User::factory()->create());
    $this->reader->refresh()->forceFill(['runner_project_fingerprint' => ''])->save();

    app(ProjectSandbox::class)->bringUpToDate($this->reader);

    expect($this->sandboxes->disks[$this->reader->id])->not->toHaveKey('/home/yak/project/plan.md');
});

it('goes on without a file that does not open, and says so', function (): void {
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    Storage::disk('artifacts')->deleteDirectory('projects');

    expect(app(ProjectSandbox::class)->bringUpToDate($this->reader))->toContain('did not open this time')
        ->and(ProjectFileUse::query()->where('thread_id', $this->reader->id)->sole()->failed_at)->not->toBeNull();
});

it('tells Claude with the next message, once, of a new version that "Try again" put in the sandbox', function (): void {
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    $sandbox = app(ProjectSandbox::class);
    $sandbox->bringUpToDate($this->reader);
    sharedByThread($this->giver, 'plan.md', 'two');
    $this->files->followThread($this->giver);
    $this->sandboxes->failures = ['tar --no-same-owner' => 'No space left on device'];
    expect($sandbox->bringUpToDate($this->reader))->toContain('did not open this time');
    $this->sandboxes->failures = [];

    $run = ActionRun::factory()->create(['kind' => DeliverProjectFilesJob::KIND, 'subject_type' => $this->reader->getMorphClass(), 'subject_id' => $this->reader->id]);
    (new DeliverProjectFilesJob($run->id, $this->reader->id))->handle();

    expect($this->sandboxes->disks[$this->reader->id]['/home/yak/project/plan.md'])->toBe('two')
        ->and($sandbox->bringUpToDate($this->reader))->toContain('have a new version')->toContain('plan.md')
        ->and($sandbox->bringUpToDate($this->reader))->toBeNull();
});

it('does not call a version new to the thread that made it from the file it got', function (): void {
    $sandbox = app(ProjectSandbox::class);
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    $sandbox->bringUpToDate($this->reader);
    sharedByThread($this->reader, 'plan.md', 'two');
    givesFile($this->reader, 'plan.md');

    expect($this->project->files()->sole()->current_version)->toBe(2)
        ->and($sandbox->bringUpToDate($this->reader))->toBeNull()
        ->and($this->sandboxes->disks[$this->reader->id]['/home/yak/project/plan.md'])->toBe('two');
});

it('does not call a version new to the research sub-thread that made it, also when its main thread got it first', function (): void {
    $child = researchInSandboxOf($this->reader);
    YakTask::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/app']);
    $sandbox = app(ProjectSandbox::class);
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    $sandbox->bringUpToDate($this->reader);
    $sandbox->bringUpToDate($child);
    sharedByThread($child, 'plan.md', 'two');
    givesFile($child, 'plan.md');

    expect($this->project->files()->sole()->current_version)->toBe(2)
        ->and($sandbox->bringUpToDate($this->reader))->toContain('have a new version')
        ->and($sandbox->bringUpToDate($child))->toBeNull();
});

it('tells a sub-thread that its main thread made a new version of the file it made', function (bool $isInSameSandbox): void {
    $child = $isInSameSandbox
        ? researchInSandboxOf($this->reader)
        : Thread::factory()->child($this->reader)->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-child']);
    YakTask::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/app']);
    $sandbox = app(ProjectSandbox::class);
    sharedByThread($child, 'plan.md', 'one');
    givesFile($child, 'plan.md');
    expect($sandbox->bringUpToDate($this->reader))->toBeNull();
    sharedByThread($this->reader, 'plan.md', 'two');
    givesFile($this->reader, 'plan.md');

    expect($this->project->files()->sole()->current_version)->toBe(2)
        ->and($sandbox->bringUpToDate($child))->toContain('have a new version')
        ->and($sandbox->bringUpToDate($child))->toBeNull()
        ->and($sandbox->bringUpToDate($this->reader))->toBeNull();
})->with(['in the sandbox of the main thread' => true, 'in its own sandbox' => false]);

it('tells a main thread of a new version that a sub-thread with its own sandbox got first', function (): void {
    $research = researchInSandboxOf($this->reader);
    $child = Thread::factory()->child($this->reader)->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-child']);
    $sandbox = app(ProjectSandbox::class);
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    $sandbox->bringUpToDate($research);
    $sandbox->bringUpToDate($this->reader);
    sharedByThread($this->giver, 'plan.md', 'two');
    $this->files->followThread($this->giver);
    $sandbox->bringUpToDate($child);

    expect($sandbox->bringUpToDate($this->reader))->toContain('have a new version');
});

it('tells the thread that made a version that it is back after a later one was withdrawn', function (bool $isInTurn): void {
    $owner = User::factory()->create();
    $private = projectThread($this->project, 'acme/app');
    $private->update(['project_id' => null, 'visibility' => ThreadVisibility::Private, 'created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id]);
    $sandbox = app(ProjectSandbox::class);
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    $move = app(ProjectMoves::class)->move($private, $this->project, $owner);
    $sandbox->bringUpToDate($private->refresh());
    sharedByThread($private, 'plan.md', 'two');
    givesFile($private, 'plan.md');
    expect($sandbox->bringUpToDate($this->giver))->toContain('have a new version');

    app(ProjectMoves::class)->undo($move, $owner);

    if ($isInTurn) {
        $this->files->followThread($this->giver);
    }

    expect($sandbox->bringUpToDate($this->giver))->toContain('have a new version')
        ->and($this->sandboxes->disks[$this->giver->id]['/home/yak/project/plan.md'])->toBe('one')
        ->and($sandbox->bringUpToDate($this->giver))->toBeNull();

    // A later version of another thread does not make the text it never changed a second file.
    $sandbox->bringUpToDate($this->reader);
    sharedByThread($this->reader, 'plan.md', 'three');
    givesFile($this->reader, 'plan.md');
    $this->files->followThread($this->giver);

    expect($this->project->files()->sole()->current_version)->toBe(4);
})->with(['between two turns' => false, 'during its turn' => true]);

it('takes an older text that a thread goes back to, also after its version came back under a new number', function (): void {
    $owner = User::factory()->create();
    $private = projectThread($this->project, 'acme/app');
    $private->update(['project_id' => null, 'visibility' => ThreadVisibility::Private, 'created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id]);
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    sharedByThread($this->giver, 'plan.md', 'two');
    $this->files->followThread($this->giver);
    $move = app(ProjectMoves::class)->move($private, $this->project, $owner);
    app(ProjectSandbox::class)->bringUpToDate($private->refresh());
    sharedByThread($private, 'plan.md', 'three');
    givesFile($private, 'plan.md');
    app(ProjectMoves::class)->undo($move, $owner);

    sharedByThread($this->giver, 'plan.md', 'one');
    $this->files->followThread($this->giver);

    $file = $this->project->files()->sole();
    expect($file->current_version)->toBe(5)
        ->and(textOf($file, 4))->toBe('two')
        ->and(textOf($file, 5))->toBe('one');
});

it('tells Claude once that a file that did not open is there now', function (bool $isTriedAgain): void {
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    $sandbox = app(ProjectSandbox::class);
    $this->sandboxes->failures = ['tar --no-same-owner' => 'No space left on device'];
    expect($sandbox->bringUpToDate($this->reader))->toContain('did not open this time')
        ->and($sandbox->bringUpToDate($this->reader))->toContain('did not open this time')->not->toContain('in the folder now');
    $this->sandboxes->failures = [];

    if ($isTriedAgain) {
        $run = ActionRun::factory()->create(['kind' => DeliverProjectFilesJob::KIND, 'subject_type' => $this->reader->getMorphClass(), 'subject_id' => $this->reader->id]);
        (new DeliverProjectFilesJob($run->id, $this->reader->id))->handle();
    }

    expect($sandbox->bringUpToDate($this->reader))->toContain('are in the folder now')->toContain('plan.md')->not->toContain('new version')
        ->and($sandbox->bringUpToDate($this->reader))->toBeNull();
})->with(['by "Try again"' => true, 'by the next message' => false]);

it('tells a main thread and the research sub-threads in its sandbox of a new version, each once', function (): void {
    [$first, $second, $late] = [researchInSandboxOf($this->reader), researchInSandboxOf($this->reader), researchInSandboxOf($this->reader)];
    $sandbox = app(ProjectSandbox::class);
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');

    foreach ([$this->reader, $first, $second] as $thread) {
        expect($sandbox->bringUpToDate($thread))->toBeNull();
    }

    sharedByThread($this->giver, 'plan.md', 'two');
    $this->files->followThread($this->giver);

    foreach ([$first, $this->reader, $second] as $thread) {
        expect($sandbox->bringUpToDate($thread))->toContain('have a new version')->toContain('plan.md')
            ->and($sandbox->bringUpToDate($thread))->toBeNull();
    }

    // It never had an older one.
    expect($sandbox->bringUpToDate($late))->toBeNull();
});

it('tells a main thread of a new version that a research sub-thread put in their new sandbox', function (): void {
    $child = researchInSandboxOf($this->reader);
    $sandbox = app(ProjectSandbox::class);
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    $sandbox->bringUpToDate($this->reader);
    sharedByThread($this->giver, 'plan.md', 'two');
    $this->files->followThread($this->giver);
    $this->sandboxes->disks[$this->reader->id] = [];

    expect($sandbox->bringUpToDate($child))->toBeNull()
        ->and($sandbox->bringUpToDate($this->reader))->toContain('have a new version');
});

it('remembers which files Claude read in a turn', function (): void {
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    app(ProjectSandbox::class)->bringUpToDate($this->reader);
    $run = TaskRun::factory()->create(['thread_id' => $this->reader->id, 'started_at' => now()]);
    ThreadEvent::query()->insert(['thread_id' => $this->reader->id, 'sequence' => 900, 'type' => 'tool', 'payload' => json_encode(['input' => ['file_path' => '/home/yak/project/plan.md']]), 'created_at' => now()]);

    app(ProjectSandbox::class)->recordReads($this->reader, $run);

    expect(ProjectFileUse::query()->where('thread_id', $this->reader->id)->sole()->read_version)->toBe(1);
});

it('follows the files of a turn that ended on another server, and remembers what Claude read there', function (): void {
    SandboxServer::factory()->create(['name' => 'runner-1']);
    reachableServer('runner-1');
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    app(ProjectSandbox::class)->bringUpToDate($this->reader);
    Thread::query()->whereKey([$this->giver->id, $this->reader->id])->update(['sandbox_host' => 'runner-1']);
    ThreadEvent::query()->insert(['thread_id' => $this->reader->id, 'sequence' => 900, 'type' => 'tool', 'payload' => json_encode(['input' => ['file_path' => '/home/yak/project/plan.md']]), 'created_at' => now()]);
    sharedByThread($this->giver, 'plan.md', 'two');

    foreach ([$this->reader, $this->giver] as $thread) {
        $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'started_at' => now(), 'agent_started_at' => now(), 'finished_at' => null]);
        $events = [];
        app(TurnFinisher::class)->finish($thread->refresh(), $run, TurnState::Completed, $events);
        app(TurnFinisher::class)->dispatch($events);
    }

    expect(ProjectFileUse::query()->where('thread_id', $this->reader->id)->sole()->read_version)->toBe(1)
        ->and($this->project->files()->sole()->current_version)->toBe(1);

    app()->call([(new CollectTurnArtifactsJob($run->id))->withFakeQueueInteractions(), 'handle']);

    expect($this->project->files()->sole()->current_version)->toBe(2);
});

it('lets the turn wait when the server goes silent while the files are copied', function (string $part): void {
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    $this->mock(SandboxManager::class)->shouldReceive('exec')->andReturnUsing(fn (Thread $thread, array $command): ProcessResult => str_contains((string) end($command), $part)
        ? throw SandboxServerUnreachable::named('runner-1')
        : Process::result());

    expect(fn () => app(ProjectSandbox::class)->bringUpToDate($this->reader))->toThrow(SandboxServerUnreachable::class)
        ->and(ProjectFileUse::query()->where('thread_id', $this->reader->id)->whereNotNull('failed_at')->exists())->toBeFalse();
})->with(['at the list' => ['cat /home/yak/project/.yak-versions.json'], 'at the archive' => ['base64 -d']]);

it('keeps a file from a closed repository away from threads and people that cannot open it', function (): void {
    $people = askGitHubWhoOpensRepositories();
    $private = Repository::factory()->create(['slug' => 'acme/secret', 'github_visibility' => GitHubVisibility::Private]);
    $shared = Repository::factory()->create(['slug' => 'acme/app', 'github_visibility' => GitHubVisibility::Private]);
    [$insider, $outsider] = User::factory()->count(2)->create();
    letOpen($private, RepositoryPermission::Write, $insider);
    letOpen($shared, RepositoryPermission::Write, $insider, $outsider);
    $people->forget();
    $secret = projectThread($this->project, 'acme/secret');
    sharedByThread($secret, 'findings.md', 'secret');
    givesFile($secret, 'findings.md');
    $files = app(ProjectFiles::class);

    expect($files->openableBy($insider, $this->project->files()->get()))->toHaveCount(1)
        ->and($files->openableBy($outsider, $this->project->files()->get()))->toHaveCount(0)
        ->and($files->readableIn($this->reader)->all())->toBe([])
        ->and($files->readableIn(projectThread($this->project, 'acme/secret')))->toHaveCount(1);
});

it('closes a file to people and threads once the connection that its thread read is no longer for them', function (): void {
    [$chosen, $other] = User::factory()->count(2)->create();
    $connection = Connection::factory()->sensitive()->create(['access' => ConnectionAccess::Everyone]);
    ThreadConnectionUse::query()->create(['root_thread_id' => $this->giver->id, 'connection_id' => $connection->id]);
    sharedByThread($this->giver, 'findings.md', 'numbers');
    givesFile($this->giver, 'findings.md');
    $all = $this->project->files()->get();
    expect($this->files->openableBy($other, $all))->toHaveCount(1)->and($this->files->readableIn($this->reader))->toHaveCount(1);

    $connection->update(['access' => ConnectionAccess::Chosen]);
    $connection->users()->attach($chosen);

    expect($this->files->openableBy($chosen, $all))->toHaveCount(1)
        ->and($this->files->openableBy($other, $all))->toHaveCount(0)
        ->and($this->files->readableIn($this->reader))->toHaveCount(0);

    // The file remembers it, also when the thread is gone.
    $this->giver->forceDelete();
    expect($this->files->openableBy($other, $this->project->files()->get()))->toHaveCount(0);
});

it('reads who may use a connection with as many queries for a big team as for a small one', function (): void {
    $connection = Connection::factory()->sensitive()->create(['access' => ConnectionAccess::Chosen]);
    ProjectFile::factory()->for($this->project)->containing('numbers')->create(['connection_ids' => [$connection->id]]);
    $connection->users()->attach(User::factory()->create());
    $queries = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        expect($this->files->readableIn($this->reader))->toHaveCount(User::query()->count() === 1 ? 1 : 0);

        return count(DB::getQueryLog());
    };
    $queries();
    $forOne = $queries();
    User::factory()->count(4)->create();

    expect($queries())->toBe($forOne);
});

it('passes the rules of a sensitive connection on to what a thread gives after it got such a file', function (): void {
    $connection = Connection::factory()->sensitive()->create(['access' => ConnectionAccess::Everyone]);
    ThreadConnectionUse::query()->create(['root_thread_id' => $this->giver->id, 'connection_id' => $connection->id]);
    sharedByThread($this->giver, 'findings.md', 'numbers');
    givesFile($this->giver, 'findings.md');
    $this->reader->update(['publish_acknowledged_at' => now()]);
    app(ProjectSandbox::class)->bringUpToDate($this->reader);
    expect($this->reader->refresh()->publish_acknowledged_at)->toBeNull();
    $this->project->files()->sole()->delete();
    sharedByThread($this->reader, 'summary.md', 'numbers in short');
    givesFile($this->reader, 'summary.md');

    $connection->update(['access' => ConnectionAccess::Chosen]);

    expect($this->files->openableBy(User::factory()->create(), $this->project->files()->get()))->toHaveCount(0);
});

it('gives an uploaded file a free name, and puts a removed one back beside a newer one', function (): void {
    $person = User::factory()->create();
    $upload = fn (string $name): ProjectFile => $this->files->upload($this->project, [UploadedFile::fake()->createWithContent($name, 'text')], $person)[0];
    $first = $upload('Où/plan (v1).MD');
    $second = $upload('Où/plan (v1).MD');

    expect($first->name)->toBe('plan -v1.md')->and($second->name)->toBe('plan -v1 2.md');

    $this->files->remove($first);
    $third = $upload('plan -v1.md');
    $this->files->restore($first->refresh());

    expect($third->name)->toBe('plan -v1.md')->and($first->refresh()->name)->toBe('plan -v1 3.md');
});
