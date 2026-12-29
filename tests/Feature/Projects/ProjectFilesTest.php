<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\ConnectionAccess;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadSandboxState;
use App\Models\Artifact;
use App\Models\Connection;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\ProjectFileUse;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Projects\ProjectFiles;
use App\Services\Projects\ProjectSandbox;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\YakToolRouter;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Http\UploadedFile;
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
        ->and(count(array_filter($this->sandboxes->commands, fn (string $command): bool => str_contains($command, 'chown yak:yak /home/yak/project'))))->toBe(1);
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

it('goes on without a file that does not open, and says so', function (): void {
    sharedByThread($this->giver, 'plan.md', 'one');
    givesFile($this->giver, 'plan.md');
    Storage::disk('artifacts')->deleteDirectory('projects');

    expect(app(ProjectSandbox::class)->bringUpToDate($this->reader))->toContain('did not open this time')
        ->and(ProjectFileUse::query()->where('thread_id', $this->reader->id)->sole()->failed_at)->not->toBeNull();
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
