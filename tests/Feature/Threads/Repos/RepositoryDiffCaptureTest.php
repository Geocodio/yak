<?php

use App\Enums\RepositoryRole;
use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxFrozen;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadDiffCapture;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\LocalGitSandboxManager;

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir() . '/yak-repo-diff-' . uniqid();
    mkdir($this->tempDir, 0777, true);
    $this->git = LocalGitSandboxManager::withRepository($this->tempDir);
    app()->instance(SandboxManager::class, $this->git);
    $this->thread = Thread::factory()->create(['repo' => 'acme/app', 'branch' => $this->git->branch, 'sandbox_state' => ThreadSandboxState::Running]);
    $this->owner = User::factory()->create();
    $this->thread->update(['owner_user_id' => $this->owner->id]);
});

afterEach(fn () => File::deleteDirectory($this->tempDir));

/** A clone of a fresh bare repository, registered as an extra of the thread. */
function extraCheckout(string $name, RepositoryRole $role): string
{
    $directory = test()->tempDir . "/{$name}";
    $seed = "{$directory}-seed";
    $bare = "{$directory}.git";
    $identity = ['git', '-c', 'user.name=S', '-c', 'user.email=s@example.com'];

    mkdir($seed, 0777, true);
    Process::path($seed)->run(['git', 'init', '-b', 'main'])->throw();
    file_put_contents("{$seed}/README.md", "{$name}\n");
    Process::path($seed)->run([...$identity, 'add', '-A'])->throw();
    Process::path($seed)->run([...$identity, 'commit', '-m', 'init'])->throw();
    Process::path(test()->tempDir)->run(['git', 'clone', '--bare', $seed, $bare])->throw();
    Process::path(test()->tempDir)->run(['git', 'clone', $bare, $directory])->throw();

    ThreadRepository::factory()->create([
        'thread_id' => test()->thread->id,
        'repo' => "acme/{$name}",
        'role' => $role,
        'sandbox_path' => $directory,
    ]);

    return $directory;
}

/** A sandbox that runs whenExtraIsRead once, just before the first command in an extra repository. */
function sandboxWithExtraReadHook(): LocalGitSandboxManager
{
    mkdir(test()->tempDir . '/hooked');
    $sandboxes = (new class extends LocalGitSandboxManager
    {
        public ?Closure $whenExtraIsRead = null;

        public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
        {
            if (($command[1] ?? null) === '-C' && $this->whenExtraIsRead !== null) {
                [$callback, $this->whenExtraIsRead] = [$this->whenExtraIsRead, null];
                $callback();
            }

            return parent::exec($thread, $command, $stdin, $env, $timeout);
        }
    })::withRepository(test()->tempDir . '/hooked');
    app()->instance(SandboxManager::class, $sandboxes);

    return $sandboxes;
}

it('keeps a diff per repository, leaves a context repository out of the totals and serves the patches', function () {
    file_put_contents($this->git->workspace . '/primary.txt', "p\n");
    $web = extraCheckout('web', RepositoryRole::Changes);
    $docs = extraCheckout('docs', RepositoryRole::Context);
    extraCheckout('idle', RepositoryRole::Changes);
    file_put_contents("{$web}/web.txt", "one\ntwo\n");
    file_put_contents("{$docs}/a.txt", "x\n");
    file_put_contents("{$docs}/b.txt", "y\n");

    $diff = app(ThreadDiffCapture::class)->capture($this->thread);
    $payload = $this->actingAs($this->owner)->getJson(route('threads.diff.show', $this->thread))->assertOk()->json('diff');
    $idle = $diff->repositories()->where('repo', 'acme/idle')->firstOrFail();
    $file = $diff->files()->where('path', 'web.txt')->firstOrFail();

    expect($diff->repositories)->toHaveCount(3)
        ->and($idle->files_count)->toBe(0)
        ->and($idle->is_throwaway)->toBeFalse()
        ->and($file->repositoryDiff->repo)->toBe('acme/web')
        ->and($payload['filesCount'])->toBe(2)
        ->and($payload['additions'])->toBe(3)
        ->and($payload['throwawayFilesCount'])->toBe(2)
        ->and(collect($payload['repositories'])->pluck('repo')->all())->toBe(['acme/app', 'acme/web', 'acme/docs', 'acme/idle'])
        ->and(collect($payload['repositories'])->pluck('isThrowaway')->all())->toBe([false, false, true, false])
        ->and(collect($payload['files'])->where('repo', 'acme/docs')->count())->toBe(2)
        ->and(collect($payload['files'])->firstWhere('path', 'primary.txt')['repo'])->toBe('acme/app');

    $this->getJson(route('threads.diff.files.show', [$this->thread, $file->id]))
        ->assertOk()->assertJsonPath('patch', fn (string $patch) => str_contains($patch, '+two'));
});

it('keeps the primary diff when an extra cannot be read', function () {
    $web = extraCheckout('web', RepositoryRole::Changes);
    File::deleteDirectory($web);
    file_put_contents($this->git->workspace . '/primary.txt', "p\n");

    $diff = app(ThreadDiffCapture::class)->capture($this->thread);

    expect($diff)->not->toBeNull()->and($diff->files_count)->toBe(1)->and($diff->repositories)->toHaveCount(0);
    $this->actingAs($this->owner)->getJson(route('threads.diff.show', $this->thread))
        ->assertJsonCount(1, 'diff.repositories')->assertJsonPath('diff.repositories.0.role', 'primary');
});

it('keeps one whole diff when two captures overlap or the sandbox is paused while an extra is read', function () {
    Exceptions::fake();
    $sandboxes = sandboxWithExtraReadHook();
    $web = extraCheckout('web', RepositoryRole::Changes);
    file_put_contents("{$web}/web.txt", "hello\n");
    $second = null;
    $sandboxes->whenExtraIsRead = function () use (&$second): void {
        $second = app(ThreadDiffCapture::class)->capture($this->thread);
    };

    $first = app(ThreadDiffCapture::class)->capture($this->thread);

    Exceptions::assertNotReported(QueryException::class);
    expect($second)->not->toBeNull()
        ->and(ThreadDiff::query()->where('thread_id', $this->thread->id)->pluck('id')->all())->toBe([$first->id])
        ->and($first->repositories()->pluck('repo')->all())->toBe(['acme/web'])
        ->and($first->files()->pluck('path')->all())->toBe(['web.txt']);

    $sandboxes->whenExtraIsRead = fn () => throw SandboxFrozen::in('exec', Process::result(errorOutput: 'Error: Instance is frozen', exitCode: 1));

    expect(app(ThreadDiffCapture::class)->capture($this->thread))->toBeNull()
        ->and(ThreadDiff::query()->where('thread_id', $this->thread->id)->pluck('id')->all())->toBe([$first->id])
        ->and($first->repositories()->pluck('repo')->all())->toBe(['acme/web']);
    Exceptions::assertNotReported(SandboxFrozen::class);
});
