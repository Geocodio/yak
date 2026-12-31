<?php

use App\Enums\DiffFileStatus;
use App\Events\ThreadDiffUpdated;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxFrozen;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadDiffCapture;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\LocalGitSandboxManager;
use Tests\Support\ScriptedSandboxManager;

it('captures what a real checkout changed, without touching the agent\'s index', function () {
    $this->freezeSecond();
    Event::fake([ThreadDiffUpdated::class]);
    $directory = sys_get_temp_dir() . '/yak-capture-' . bin2hex(random_bytes(6));
    mkdir($directory);

    try {
        $git = LocalGitSandboxManager::withRepository($directory);
        app()->instance(SandboxManager::class, $git);
        $thread = Thread::factory()->create(['branch' => $git->branch, 'sandbox_state' => 'running']);
        $run = TaskRun::factory()->create(['thread_id' => $thread->id]);
        $write = fn (string $path, string $contents) => file_put_contents("{$git->workspace}/{$path}", $contents);
        $commit = function () use ($git, $thread): void {
            $git->exec($thread, ['git', 'add', '-A']);
            $git->exec($thread, ['git', '-c', 'user.name=A', '-c', 'user.email=a@example.com', 'commit', '-m', 'Work']);
        };

        $empty = app(ThreadDiffCapture::class)->capture($thread);

        expect([$empty->files_count, $empty->additions, $empty->deletions, $empty->is_truncated])->toBe([0, 0, 0, false])
            ->and($empty->base_sha)->toBe($empty->head_sha)
            ->and($empty->task_run_id)->toBe($run->id)
            ->and($empty->captured_at->toIso8601String())->toBe(now()->toIso8601String());

        $write('keep.txt', "one\ntwo\nthree\n");
        $write('gone.txt', "bye\n");
        $write('old-name.txt', "a\nb\nc\nd\ne\nf\ng\nh\n");
        $write('old.bin', "\0old-binary\0");
        $commit();
        $git->exec($thread, ['git', 'push', 'origin', 'HEAD:refs/heads/main']);

        $write('keep.txt', "one\ntwo\nTHREE\n");
        $write('committed.txt', "committed\n");
        $commit();
        unlink("{$git->workspace}/gone.txt");
        unlink("{$git->workspace}/old.bin");
        rename("{$git->workspace}/old-name.txt", "{$git->workspace}/new-name.txt");
        $write('new image.bin', "\0\1\2");
        $write('-rf', "dash\n");
        $write("caf\u{e9}-日本.txt", "caf\xE9\n");
        $write('ignored.log', "no\n");
        $status = $git->exec($thread, ['git', 'status', '--porcelain'])->output();
        $git->git(['clone', $git->bare, "{$directory}/lib"]);
        file_put_contents("{$directory}/lib/lib.bin", "\0\1\2\3");
        ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/lib', 'sandbox_path' => "{$directory}/lib"]);

        $diff = app(ThreadDiffCapture::class)->capture($thread);
        $library = $diff->repositories->sole();
        expect($library->files->map(fn ($file) => [$file->path, $file->size_bytes])->all())->toBe([['lib.bin', 4]])
            ->and($library->base_sha)->toBe($git->git(['rev-parse', 'main']));
        $files = $diff->files->whereNull('thread_diff_repository_id')->mapWithKeys(fn ($file) => [$file->path => [
            $file->status, $file->old_path, $file->additions, $file->deletions, $file->is_binary, $file->size_bytes, $file->is_too_large,
        ]])->all();

        expect($files)->toEqual([
            '-rf' => [DiffFileStatus::Added, null, 1, 0, false, null, false],
            "caf\u{e9}-日本.txt" => [DiffFileStatus::Added, null, 1, 0, false, null, false],
            'committed.txt' => [DiffFileStatus::Added, null, 1, 0, false, null, false],
            'gone.txt' => [DiffFileStatus::Deleted, null, 0, 1, false, null, false],
            'keep.txt' => [DiffFileStatus::Modified, null, 1, 1, false, null, false],
            'new image.bin' => [DiffFileStatus::Added, null, null, null, true, 3, false],
            'new-name.txt' => [DiffFileStatus::Renamed, 'old-name.txt', 0, 0, false, null, false],
            'old.bin' => [DiffFileStatus::Deleted, null, null, null, true, 12, false],
        ])->and([$diff->files_count, $diff->additions, $diff->deletions])->toBe([8, 4, 2])
            ->and($diff->files->firstWhere('path', 'keep.txt')->patch)->toContain("-three\n+THREE\n")
            ->and($diff->files->firstWhere('path', '-rf')->patch)->toContain('+dash')
            ->and($diff->files->firstWhere('path', 'new image.bin')->patch)->toBeNull()
            ->and(mb_check_encoding((string) $diff->files->firstWhere('path', "caf\u{e9}-日本.txt")->patch, 'UTF-8'))->toBeTrue()
            ->and($diff->base_sha)->toBe($git->git(['rev-parse', 'main']))
            ->and($diff->head_sha)->toBe(trim($git->exec($thread, ['git', 'rev-parse', 'HEAD'])->output()))
            ->and($git->exec($thread, ['git', 'status', '--porcelain'])->output())->toBe($status)
            ->and(ThreadDiff::query()->pluck('id')->all())->toBe([$diff->id]);

        Event::assertDispatched(ThreadDiffUpdated::class, fn (ThreadDiffUpdated $event) => $event->thread->is($thread) && $event->diff->is($diff));
        Event::assertDispatchedTimes(ThreadDiffUpdated::class, 2);
    } finally {
        File::deleteDirectory($directory);
    }
});

it('stores no patch past the file cap or the total cap', function () {
    config(['yak.threads.diff_max_bytes' => 40]);
    $thread = Thread::factory()->create(['sandbox_state' => 'running']);
    $sizes = ['a' => 10, 'b' => 11, 'c' => 10, 'd' => 10, 'e' => 8, 'f' => 3, 'g' => 2, 'h' => 2];
    ScriptedSandboxManager::repository(
        array_map(fn (string $path): array => ['M', $path], array_keys($sizes)),
        fn (array $command) => in_array('--', $command, true) ? Process::result(str_repeat('x', $sizes[end($command)] - 1)) : null,
    );

    $diff = app(ThreadDiffCapture::class)->capture($thread);

    expect(ThreadDiffCapture::maxFileBytes())->toBe(10)
        ->and($diff->files->mapWithKeys(fn ($file) => [$file->path => [strlen((string) $file->patch), $file->is_too_large]])->all())->toBe([
            'a' => [10, false],
            'b' => [0, true],
            'c' => [10, false],
            'd' => [10, false],
            'e' => [8, false],
            'f' => [0, true],
            'g' => [2, false],
            'h' => [0, true],
        ])
        ->and($diff->is_truncated)->toBeTrue();
});

it('is truncated by one patch that no longer fits the total', function () {
    config(['yak.threads.diff_max_bytes' => 40]);
    $thread = Thread::factory()->create(['sandbox_state' => 'running']);
    ScriptedSandboxManager::repository(
        array_map(fn (string $path): array => ['M', $path], ['a', 'b', 'c', 'd', 'e']),
        fn (array $command) => in_array('--', $command, true) ? Process::result(str_repeat('x', 8)) : null,
    );

    $diff = app(ThreadDiffCapture::class)->capture($thread);

    expect($diff->files->where('is_too_large', true)->pluck('path')->all())->toBe(['e'])
        ->and($diff->is_truncated)->toBeTrue();
});

it('is not truncated by one file over the per-file cap', function () {
    config(['yak.threads.diff_max_bytes' => 40]);
    $thread = Thread::factory()->create(['sandbox_state' => 'running']);
    ScriptedSandboxManager::repository([['M', 'a']], fn (array $command) => in_array('--', $command, true) ? Process::result(str_repeat('x', 10)) : null);

    expect(app(ThreadDiffCapture::class)->capture($thread)->is_truncated)->toBeFalse();
});

it('stops asking git for patches after 500 files', function () {
    $thread = Thread::factory()->create(['sandbox_state' => 'running']);
    $sandbox = ScriptedSandboxManager::repository(array_map(fn (int $number): array => ['M', sprintf('f%03d', $number)], range(1, 501)));

    $diff = app(ThreadDiffCapture::class)->capture($thread);

    expect($diff->files_count)->toBe(501)
        ->and($diff->is_truncated)->toBeTrue()
        ->and($diff->files->where('is_too_large', true)->pluck('path')->all())->toBe(['f501'])
        ->and($sandbox->ran(' -- '))->toBe(500);
});

it('compares with the repository\'s default branch and falls back to the head without a merge base', function () {
    Repository::factory()->create(['slug' => 'acme/widgets', 'default_branch' => 'develop']);
    $thread = Thread::factory()->create(['repo' => 'acme/widgets', 'sandbox_state' => 'running']);
    $sandbox = ScriptedSandboxManager::repository(
        [['C100', 'copy', 'original'], ['T', 'typed']],
        fn (array $command) => in_array('fetch', $command, true) || in_array('merge-base', $command, true) ? Process::result('not-a-base', 'no', 1) : null,
    );

    $diff = app(ThreadDiffCapture::class)->capture($thread);

    expect($diff->base_sha)->toBe('headsha')
        ->and($diff->files->mapWithKeys(fn ($file) => [$file->path => [$file->status, $file->old_path]])->all())->toBe([
            'copy' => [DiffFileStatus::Renamed, 'original'],
            'typed' => [DiffFileStatus::Modified, null],
        ])
        ->and($sandbox->ran('fetch --no-tags origin +refs/heads/develop:refs/remotes/origin/develop'))->toBe(1)
        ->and($sandbox->ran('merge-base HEAD origin/develop'))->toBe(1)
        ->and($sandbox->ran(' -- original copy'))->toBe(1)
        ->and($sandbox->ran('rm -f /tmp/yak-diff-index-'))->toBe(1)
        // No binary file, so no command that asks for sizes.
        ->and($sandbox->ran('cat-file'))->toBe(0);
});

it('leaves a size empty when git cannot say', function (string $answer, int $exitCode, array $sizes) {
    $thread = Thread::factory()->create(['sandbox_state' => 'running']);
    ScriptedSandboxManager::repository([['A', 'a.bin'], ['D', 'b.bin'], ['A', "new\nline.bin"]], fn (array $command) => match (true) {
        in_array('--numstat', $command, true) => Process::result("-\t-\ta.bin\0-\t-\tb.bin\0-\t-\tnew\nline.bin\0"),
        $command[0] === 'sh' => Process::result($answer, '', $exitCode),
        default => null,
    });

    $diff = app(ThreadDiffCapture::class)->capture($thread);

    expect($diff->files->pluck('size_bytes', 'path')->all())->toBe($sizes);
})->with([
    'sizes in order' => ["x 5\ny 7\nz 9\n", 0, ['a.bin' => 5, 'b.bin' => 7, "new\nline.bin" => null]],
    'one is missing' => ["x missing\ny 7\n", 0, ['a.bin' => null, 'b.bin' => 7, "new\nline.bin" => null]],
    'the command failed' => ["x 5\n", 1, ['a.bin' => null, 'b.bin' => null, "new\nline.bin" => null]],
]);

it('keeps the previous diff when git fails, and reports it without repository addresses', function () {
    Exceptions::fake();
    Event::fake([ThreadDiffUpdated::class]);
    $thread = Thread::factory()->create(['sandbox_state' => 'running']);
    $previous = ThreadDiff::factory()->for($thread)->create();
    $sandbox = ScriptedSandboxManager::repository([], fn (array $command) => in_array('read-tree', $command, true)
        ? Process::result('', 'fatal: https://x-access-token:secret@github.com/acme/widgets gone', 128)
        : null);

    expect(app(ThreadDiffCapture::class)->capture($thread))->toBeNull()
        ->and(ThreadDiff::query()->pluck('id')->all())->toBe([$previous->id])
        ->and($sandbox->ran('rm -f /tmp/yak-diff-index-'))->toBe(1);

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === "Diff command failed for thread {$thread->id} (exit 128): fatal: [url] gone");
    Event::assertNotDispatched(ThreadDiffUpdated::class);
});

it('keeps the previous diff without a report when the sandbox is paused under the capture', function (string $frozenAt) {
    Exceptions::fake();
    Event::fake([ThreadDiffUpdated::class]);
    $thread = Thread::factory()->create(['sandbox_state' => 'running']);
    ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/lib', 'sandbox_path' => '/extras/lib']);
    $previous = ThreadDiff::factory()->for($thread)->create();
    ScriptedSandboxManager::repository([['A', 'a.bin']], function (array $command) use ($frozenAt) {
        if (str_contains(implode(' ', $command), $frozenAt)) {
            throw SandboxFrozen::in('exec', Process::result(errorOutput: 'Error: Instance is frozen', exitCode: 1));
        }

        return in_array('--numstat', $command, true) ? Process::result("-\t-\ta.bin\0") : null;
    });

    expect(app(ThreadDiffCapture::class)->capture($thread))->toBeNull()
        ->and(ThreadDiff::query()->pluck('id')->all())->toBe([$previous->id]);

    Exceptions::assertNothingReported();
    Event::assertNotDispatched(ThreadDiffUpdated::class);
})->with(['in the primary' => 'rev-parse', 'while sizing a binary file' => 'cat-file', 'in another repository' => '-C /extras/lib rev-parse']);

it('reports a sandbox that cannot run a command only when Yak is not stopping or deleting it', function (string $failsAt, ?Closure $arrange, bool $isReported) {
    Exceptions::fake();
    Event::fake([ThreadDiffUpdated::class]);
    $thread = Thread::factory()->create(['sandbox_state' => 'running']);
    ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/lib', 'sandbox_path' => '/extras/lib']);
    $previous = ThreadDiff::factory()->for($thread)->create();
    ScriptedSandboxManager::repository([], function (array $command) use ($failsAt, $arrange, $thread) {
        if (str_contains(implode(' ', $command), $failsAt)) {
            $arrange?->__invoke($thread);

            throw SandboxCommandFailed::for('exec', Process::result(errorOutput: 'Error: Failed to retrieve PID of executing child process', exitCode: 255));
        }

        return null;
    });

    expect(app(ThreadDiffCapture::class)->capture($thread))->toBeNull()
        ->and(ThreadDiff::query()->pluck('id')->all())->toBe([$previous->id]);

    $isReported ? Exceptions::assertReported(SandboxCommandFailed::class) : Exceptions::assertNothingReported();
    Event::assertNotDispatched(ThreadDiffUpdated::class);
})->with([
    'the removal still runs' => ['rev-parse', fn (Thread $thread) => Cache::lock("thread-sandbox:{$thread->id}", 60)->get(), false],
    'the removal has ended' => ['rev-parse', fn (Thread $thread) => Thread::query()->whereKey($thread->id)->update(['sandbox_state' => 'destroyed']), false],
    'the removal reaches another repository' => ['-C /extras/lib rev-parse', fn (Thread $thread) => Cache::lock("thread-sandbox:{$thread->id}", 60)->get(), false],
    'nobody removes it' => ['rev-parse', null, true],
]);

it('stores each ready repository beside the primary and skips one it cannot read', function () {
    Exceptions::fake();
    $thread = Thread::factory()->create(['repo' => 'workspace', 'sandbox_state' => 'running']);
    $add = fn (string $repo, string $role, string $status = 'ready') => ThreadRepository::factory()->create([
        'thread_id' => $thread->id, 'repo' => $repo, 'role' => $role, 'setup_status' => $status, 'sandbox_path' => "/extras/{$repo}",
    ]);
    $add('acme/primary', 'primary');
    $add('acme/changes', 'changes');
    $add('acme/broken', 'changes');
    $add('acme/context', 'context');
    $add('acme/pending', 'changes', 'pending');
    ScriptedSandboxManager::repository([['M', 'a']], fn (array $command) => str_contains(implode(' ', $command), '/extras/acme/broken rev-parse') ? Process::result('', 'gone', 1) : null);

    $diff = app(ThreadDiffCapture::class)->capture($thread);

    expect([$diff->files_count, $diff->additions, $diff->base_sha, $diff->head_sha, $diff->is_truncated])->toBe([0, 0, '', '', false])
        ->and($diff->repositories->map(fn ($repository) => [
            $repository->repo, $repository->role->value, $repository->base_sha, $repository->head_sha, $repository->files_count,
            $repository->additions, $repository->deletions, $repository->is_throwaway, $repository->files->pluck('path')->all(),
        ])->all())->toBe([
            ['acme/changes', 'changes', 'basesha', 'headsha', 1, 2, 1, false, ['a']],
            ['acme/context', 'context', 'basesha', 'headsha', 1, 2, 1, true, ['a']],
        ])
        ->and($diff->files->pluck('thread_diff_repository_id')->all())->toEqualCanonicalizing($diff->repositories->pluck('id')->all());

    Exceptions::assertReported(RuntimeException::class);
});
