<?php

use App\Enums\ApiRequestSender;
use App\Enums\ApiResponseState;
use App\Enums\RepositoryRole;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\Threads\FingerprintThreadCodeJob;
use App\Jobs\Threads\SendApiRequestJob;
use App\Listeners\CaptureThreadDiff;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Models\ThreadRepository;
use App\Services\Threads\Api\ApiRequestCards;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Api\ApiTestKey;
use App\Services\Threads\Api\CodeFingerprint;
use App\Services\Threads\Api\SandboxCurl;
use App\Services\Threads\Api\TimeLimit;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadDiffCapture;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\LocalGitSandboxManager;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../../Support/ApiRequestHelpers.php';

beforeEach(function (): void {
    $this->tempDir = sys_get_temp_dir() . '/yak-fingerprint-' . uniqid();
    mkdir($this->tempDir, 0777, true);
    $this->git = LocalGitSandboxManager::withRepository($this->tempDir);
    app()->instance(SandboxManager::class, $this->git);
    $this->thread = Thread::factory()->create(['branch' => $this->git->branch, 'sandbox_state' => ThreadSandboxState::Running]);
    $this->take = fn (): ?string => app(CodeFingerprint::class)->take($this->thread);
});

afterEach(fn () => File::deleteDirectory($this->tempDir));

/** @return list<string> every file under a directory with its size, in a fixed order */
function fingerprintTree(string $directory): array
{
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = $file->getPathname() . ':' . $file->getSize();
    }

    sort($files);

    return $files;
}

function fingerprintCheckout(string $path): string
{
    mkdir($path, 0777, true);
    Process::path($path)->run(['git', 'init', '-b', 'main'])->throw();
    file_put_contents("{$path}/a.txt", "a\n");

    return $path;
}

it('gives the same value twice in a row', function () {
    $first = ($this->take)();

    expect($first)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and(($this->take)())->toBe($first)
        ->and($this->thread->fresh()->code_fingerprint)->toBe($first);
});

it('changes for an edited, a new and a deleted file and not for an ignored one', function () {
    $workspace = $this->git->workspace;
    $base = ($this->take)();

    file_put_contents("{$workspace}/ignored.log", 'noise');
    expect(($this->take)())->toBe($base);

    file_put_contents("{$workspace}/README.md", "edited\n");
    $edited = ($this->take)();
    file_put_contents("{$workspace}/new.txt", "new\n");
    $added = ($this->take)();
    unlink("{$workspace}/README.md");
    $deleted = ($this->take)();

    expect([$base, $edited, $added, $deleted])->each->toBeString()
        ->and(array_unique([$base, $edited, $added, $deleted]))->toHaveCount(4);
});

it('leaves the real index, the object store and the working tree as they were, and is not stopped by a lock file', function () {
    $workspace = $this->git->workspace;
    file_put_contents("{$workspace}/new.txt", "untracked\n");
    file_put_contents("{$workspace}/.git/index.lock", '');
    $index = file_get_contents("{$workspace}/.git/index");
    $objects = fingerprintTree("{$workspace}/.git/objects");
    $tree = fingerprintTree($workspace);

    expect(($this->take)())->toBeString()
        ->and(file_get_contents("{$workspace}/.git/index"))->toBe($index)
        ->and(fingerprintTree("{$workspace}/.git/objects"))->toBe($objects)
        ->and(fingerprintTree($workspace))->toBe($tree)
        ->and(file_exists("{$workspace}/.git/index.lock"))->toBeTrue()
        ->and(glob(sys_get_temp_dir() . '/yak-fingerprint.*'))->toBe([]);
});

it('works in a repository without commits and without an index', function () {
    $empty = fingerprintCheckout("{$this->tempDir}/empty");
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'role' => RepositoryRole::Primary, 'sandbox_path' => $this->git->workspace]);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'role' => RepositoryRole::Context, 'repo' => 'acme/empty', 'sandbox_path' => $empty]);

    expect(file_exists("{$empty}/.git/index"))->toBeFalse()
        ->and(($this->take)())->toBeString()
        ->and(file_exists("{$empty}/.git/index"))->toBeFalse();
});

it('combines several checkouts and changes when either changes or they swap', function () {
    $other = fingerprintCheckout("{$this->tempDir}/other");
    $twin = fingerprintCheckout("{$this->tempDir}/twin");
    file_put_contents("{$this->git->workspace}/a.txt", "a\n");
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'role' => RepositoryRole::Primary, 'sandbox_path' => $this->git->workspace]);
    $row = ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'role' => RepositoryRole::Context, 'repo' => 'acme/other', 'sandbox_path' => $other]);

    $both = ($this->take)();
    file_put_contents("{$other}/a.txt", "changed\n");
    $otherChanged = ($this->take)();
    file_put_contents("{$this->git->workspace}/a.txt", "changed\n");
    $primaryChanged = ($this->take)();
    $row->update(['sandbox_path' => $twin]);
    $moved = ($this->take)();

    expect(array_unique([$both, $otherChanged, $primaryChanged, $moved]))->toHaveCount(4);
});

it('gives a different value when two checkouts swap their content', function () {
    $one = fingerprintCheckout("{$this->tempDir}/one");
    $two = fingerprintCheckout("{$this->tempDir}/two");
    file_put_contents("{$one}/a.txt", "one\n");
    file_put_contents("{$two}/a.txt", "two\n");
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'role' => RepositoryRole::Primary, 'sandbox_path' => $this->git->workspace]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'role' => RepositoryRole::Context, 'repo' => 'acme/two', 'sandbox_path' => $one]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'role' => RepositoryRole::Context, 'repo' => 'acme/three', 'sandbox_path' => $two]);

    $before = app(CodeFingerprint::class)->take($thread);
    file_put_contents("{$one}/a.txt", "two\n");
    file_put_contents("{$two}/a.txt", "one\n");

    expect(app(CodeFingerprint::class)->take($thread))->toBeString()->not->toBe($before);
});

it('publishes a change only when a stored value differs and the thread has requests', function () {
    $publisher = $this->mock(ThreadEventPublisher::class);
    $publisher->shouldReceive('append')->once()->withArgs(fn (int $id, string $type, array $data, bool $isStored = true): bool => $id === $this->thread->id && $type === 'api_requests.changed' && ! $isStored);

    ($this->take)();
    file_put_contents("{$this->git->workspace}/new.txt", "x\n");
    ($this->take)();

    ThreadApiRequest::factory()->create(['thread_id' => $this->thread->id]);
    ($this->take)();
    file_put_contents("{$this->git->workspace}/new.txt", "y\n");
    ($this->take)();
});

it('gives null for a failing git and never overwrites the stored value', function () {
    $stored = ($this->take)();
    $fake = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $fake);
    $fake->queueExecResult(Process::result(errorOutput: 'fatal', exitCode: 128));
    $fake->queueExecResult(Process::result(output: 'not a tree id'));

    expect(app(CodeFingerprint::class)->take($this->thread))->toBeNull()
        ->and(app(CodeFingerprint::class)->take($this->thread))->toBeNull()
        ->and($this->thread->fresh()->code_fingerprint)->toBe($stored);
});

it('queues a fingerprint job at the end of a turn that has API requests, also when the diff capture failed', function () {
    Queue::fake();
    ThreadApiRequest::factory()->create(['thread_id' => $this->thread->id]);
    $this->mock(ThreadDiffCapture::class)->shouldReceive('capture')->once()->andReturn(null);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Failed]);

    app(CaptureThreadDiff::class)->handleFailed(new TurnFailed($run));

    Queue::assertPushedOn('yak-api-requests', FingerprintThreadCodeJob::class, fn (FingerprintThreadCodeJob $job): bool => $job->threadId === $this->thread->id && $job->tries === 1);
});

it('queues no fingerprint job for a thread without API requests', function () {
    Queue::fake();
    $this->mock(ThreadDiffCapture::class)->shouldReceive('capture')->once()->andReturn(null);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);

    app(CaptureThreadDiff::class)->handleCompleted(new TurnCompleted($run));

    Queue::assertNothingPushed();
});

it('takes the fingerprint in the job, skips a sandbox that is not running and lets nothing escape', function () {
    (new FingerprintThreadCodeJob($this->thread->id))->handle(app(CodeFingerprint::class));
    expect($this->thread->fresh()->code_fingerprint)->toMatch('/\A[0-9a-f]{64}\z/');

    $stopped = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Stopped]);
    (new FingerprintThreadCodeJob($stopped->id))->handle(app(CodeFingerprint::class));
    (new FingerprintThreadCodeJob(0))->handle(app(CodeFingerprint::class));
    expect($stopped->fresh()->code_fingerprint)->toBeNull()
        ->and(array_filter($this->git->calls, fn (array $call): bool => ($call['threadId'] ?? null) === $stopped->id))->toBe([]);

    $failing = Mockery::mock(CodeFingerprint::class);
    $failing->shouldReceive('take')->andThrow(new RuntimeException('boom'));
    (new FingerprintThreadCodeJob($this->thread->id))->handle($failing);
});

it('does not let a split index write into the real git directory', function () {
    $workspace = $this->git->workspace;
    Process::path($workspace)->run(['git', 'config', 'core.splitIndex', 'true'])->throw();
    Process::path($workspace)->run(['git', 'config', 'splitIndex.maxPercentChange', '1'])->throw();
    foreach (['one', 'two', 'three', 'five', 'six', 'seven'] as $name) {
        file_put_contents("{$workspace}/{$name}.txt", "{$name}\n");
    }
    Process::path($workspace)->run(['git', 'add', '-A'])->throw();
    Process::path($workspace)->run(['git', 'update-index', '--split-index'])->throw();
    file_put_contents("{$workspace}/four.txt", "four\n");
    $before = fingerprintTree("{$workspace}/.git");

    expect(($this->take)())->toBeString()
        ->and(fingerprintTree("{$workspace}/.git"))->toBe($before);
});

it('removes the temporary directory of a killed run after an hour and keeps a fresh one', function () {
    $temporary = "{$this->tempDir}/tmp";
    mkdir("{$temporary}/yak-fingerprint.old", 0777, true);
    mkdir("{$temporary}/yak-fingerprint.new", 0777, true);
    touch("{$temporary}/yak-fingerprint.old", time() - 7200);

    Process::path($this->git->workspace)->env(['TMPDIR' => $temporary])->run(['bash', '-c', CodeFingerprint::SCRIPT, 'yak-fingerprint', '.'])->throw();

    expect(is_dir("{$temporary}/yak-fingerprint.old"))->toBeFalse()
        ->and(is_dir("{$temporary}/yak-fingerprint.new"))->toBeTrue()
        ->and(glob("{$temporary}/yak-fingerprint.*"))->toBe(["{$temporary}/yak-fingerprint.new"]);
});

it('stops git and leaves nothing behind when the script is terminated', function (int $signal) {
    $temporary = "{$this->tempDir}/tmp";
    $bin = "{$this->tempDir}/bin";
    mkdir($temporary, 0777, true);
    mkdir($bin, 0777, true);
    $realGit = trim(Process::run(['bash', '-c', 'command -v git'])->output());
    // The rename makes the file appear with the process id already in it, so the wait below never reads an empty one.
    file_put_contents("{$bin}/git", "#!/bin/sh\ncase \" \$* \" in *\" add \"*) echo \$\$ > {$this->tempDir}/slow.tmp; mv {$this->tempDir}/slow.tmp {$this->tempDir}/slow.pid; exec sleep 30 ;; esac\nexec {$realGit} \"\$@\"\n");
    chmod("{$bin}/git", 0755);

    $process = Process::path($this->git->workspace)->env(['TMPDIR' => $temporary, 'PATH' => "{$bin}:" . getenv('PATH')])->start(['bash', '-c', CodeFingerprint::SCRIPT, 'yak-fingerprint', '.']);
    $deadline = microtime(true) + 10;
    while (! file_exists("{$this->tempDir}/slow.pid") && microtime(true) < $deadline) {
        usleep(50000);
    }
    $slow = (int) trim((string) file_get_contents("{$this->tempDir}/slow.pid"));
    expect($slow)->toBeGreaterThan(0)->and(glob("{$temporary}/yak-fingerprint.*"))->toHaveCount(1);

    $process->signal($signal);
    $process->wait();
    waitUntilFingerprintCleanedUp($temporary, $slow);

    expect(glob("{$temporary}/yak-fingerprint.*"))->toBe([])
        ->and(posix_kill($slow, 0))->toBeFalse();
})->with([[SIGTERM], [SIGHUP]]);

it('leaves nothing behind when a signal arrives as the cleanup starts', function () {
    $temporary = "{$this->tempDir}/tmp";
    mkdir($temporary);
    $script = str_replace("cleanup() {\n", "cleanup() {\n  [ -n \"\$signalled\" ] || { signalled=1; kill -TERM \$\$; }\n", CodeFingerprint::SCRIPT, $replaced);

    $result = Process::path($this->git->workspace)->env(['TMPDIR' => $temporary])->run(['bash', '-c', $script, 'yak-fingerprint', '.']);

    expect($replaced)->toBe(1)
        ->and($result->exitCode())->toBe(143)
        ->and(glob("{$temporary}/yak-fingerprint.*"))->toBe([]);
});

it('gives null while another fingerprint of the thread runs and never lets an older one replace a newer one', function () {
    $stored = ($this->take)();
    file_put_contents("{$this->git->workspace}/new.txt", "x\n");
    $lock = Cache::lock("code-fingerprint:{$this->thread->id}", 30);
    expect($lock->get())->toBeTrue();

    $impatient = new CodeFingerprint($this->git, app(ApiRequests::class), app(ApiRequestCards::class), 1);
    $startedAt = microtime(true);

    expect($impatient->take($this->thread))->toBeNull()
        ->and(microtime(true) - $startedAt)->toBeLessThan(5)
        ->and($this->thread->fresh()->code_fingerprint)->toBe($stored);

    $lock->release();

    expect($impatient->take($this->thread))->toBeString()->not->toBe($stored)
        ->and(Cache::lock("code-fingerprint:{$this->thread->id}", 5)->get())->toBeTrue();
});

it('gives one event for one change however many fingerprints run', function () {
    ThreadApiRequest::factory()->create(['thread_id' => $this->thread->id]);
    ($this->take)();
    $publisher = $this->mock(ThreadEventPublisher::class);
    $publisher->shouldReceive('append')->once();
    file_put_contents("{$this->git->workspace}/new.txt", "x\n");

    $values = [($this->take)(), ($this->take)(), ($this->take)()];

    expect(array_unique($values))->toHaveCount(1);
});

it('switches off every configured filter, also a required one with a name that has spaces, dots and equal signs', function () {
    $workspace = $this->git->workspace;
    $marker = "{$this->tempDir}/marker";
    foreach (['plain', 'my filter.v=2'] as $name) {
        Process::path($workspace)->run(['git', 'config', "filter.{$name}.clean", "touch {$marker}; cat"])->throw();
        Process::path($workspace)->run(['git', 'config', "filter.{$name}.process", "touch {$marker}; false"])->throw();
        Process::path($workspace)->run(['git', 'config', "filter.{$name}.required", 'true'])->throw();
    }
    file_put_contents("{$workspace}/.gitattributes", "*.dat filter=plain\n*.bin filter=my filter.v=2\n");
    file_put_contents("{$workspace}/a.dat", "one\n");
    file_put_contents("{$workspace}/b.bin", "one\n");

    $first = ($this->take)();
    file_put_contents("{$workspace}/a.dat", "two\n");
    $second = ($this->take)();

    expect($first)->toBeString()->and($second)->toBeString()->not->toBe($first)
        ->and(file_exists($marker))->toBeFalse();
});

it('runs git in the sandbox path of the primary checkout and not in the working directory', function () {
    $other = fingerprintCheckout("{$this->tempDir}/primary");
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'role' => RepositoryRole::Primary, 'sandbox_path' => $other]);

    $base = ($this->take)();
    file_put_contents("{$this->git->workspace}/new.txt", "x\n");
    $workspaceChanged = ($this->take)();
    file_put_contents("{$other}/a.txt", "changed\n");

    expect($workspaceChanged)->toBe($base)->and(($this->take)())->not->toBe($base);
});

it('notices a change of the same size right after the index was written', function () {
    $workspace = $this->git->workspace;
    Process::path($workspace)->run(['git', 'config', 'core.trustctime', 'false'])->throw();
    file_put_contents("{$workspace}/same.txt", "aaaa\n");
    Process::path($workspace)->run(['git', 'add', '-A'])->throw();
    $first = ($this->take)();
    Process::path($workspace)->run(['cp', '-p', "{$workspace}/same.txt", "{$this->tempDir}/reference"])->throw();
    sleep(2);
    file_put_contents("{$workspace}/same.txt", "bbbb\n");
    Process::path($workspace)->run(['touch', '-r', "{$this->tempDir}/reference", "{$workspace}/same.txt"])->throw();
    Process::path($workspace)->run(['touch', '-r', "{$this->tempDir}/reference", "{$workspace}/.git/index"])->throw();

    expect(($this->take)())->not->toBe($first);
});

it('follows a relative alternate and gives null for a path it cannot pass on', function () {
    $source = fingerprintCheckout("{$this->tempDir}/source");
    Process::path($source)->run(['git', 'add', '-A'])->throw();
    Process::path($source)->run(['git', '-c', 'user.name=A', '-c', 'user.email=a@example.com', 'commit', '-m', 'one'])->throw();
    Process::path($this->tempDir)->run(['git', 'clone', '--shared', $source, "{$this->tempDir}/shared"])->throw();
    file_put_contents("{$this->tempDir}/shared/.git/objects/info/alternates", "../../../source/.git/objects\n");
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'role' => RepositoryRole::Primary, 'sandbox_path' => "{$this->tempDir}/shared"]);

    expect(($this->take)())->toBeString();

    file_put_contents("{$this->tempDir}/shared/.git/objects/info/alternates", "{$source}/.git/objects:/elsewhere\n");

    expect(($this->take)())->toBeNull();
});

it('works in a linked worktree and in a repository with a submodule', function () {
    $workspace = $this->git->workspace;
    // Git's automatic maintenance runs detached after a commit or a fetch, and its lock and repacks would change the
    // `.git` tree this test compares.
    $identity = ['git', '-c', 'maintenance.auto=false', '-c', 'gc.auto=0', '-c', 'user.name=A', '-c', 'user.email=a@example.com'];
    Process::path($workspace)->run([...$identity, 'commit', '--allow-empty', '-m', 'base'])->throw();
    Process::path($workspace)->run(['git', 'worktree', 'add', "{$this->tempDir}/linked"])->throw();
    $inner = fingerprintCheckout("{$this->tempDir}/inner");
    Process::path($inner)->run(['git', 'add', '-A'])->throw();
    Process::path($inner)->run([...$identity, 'commit', '-m', 'inner'])->throw();
    Process::path($workspace)->run([...$identity, '-c', 'protocol.file.allow=always', 'submodule', 'add', $inner, 'sub'])->throw();

    $linked = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    ThreadRepository::factory()->create(['thread_id' => $linked->id, 'role' => RepositoryRole::Primary, 'sandbox_path' => "{$this->tempDir}/linked"]);
    $first = app(CodeFingerprint::class)->take($linked);
    file_put_contents("{$this->tempDir}/linked/new.txt", "x\n");

    $submodule = ($this->take)();
    Process::path("{$workspace}/sub")->run([...$identity, 'commit', '--allow-empty', '-m', 'move'])->throw();
    $git = fingerprintTree("{$workspace}/.git");

    expect($first)->toBeString()
        ->and(app(CodeFingerprint::class)->take($linked))->not->toBe($first)
        ->and($submodule)->toBeString()
        ->and(($this->take)())->not->toBe($submodule)
        ->and(fingerprintTree("{$workspace}/.git"))->toBe($git);
});

it('runs the fingerprint under the limit inside the sandbox and gives the host a little longer', function () {
    $fake = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $fake);
    $fake->queueExecResult(Process::result(output: str_repeat('a', 40)));
    ($this->take)();
    $calls = array_values(array_filter($fake->calls, fn (array $call): bool => ($call['arguments']['command'][3] ?? null) === 'yak-time-limit'));

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['arguments']['timeout'])->toBe((int) $calls[0]['arguments']['command'][4] + TimeLimit::HOST_RESERVE_SECONDS);
});

it('hands the limit and the command to timeout as arguments', function () {
    $bin = "{$this->tempDir}/bin";
    mkdir($bin);
    file_put_contents("{$bin}/timeout", "#!/bin/sh\nprintf '%s\\n' \"\$@\" > {$this->tempDir}/timeout.args\nshift 2\nexec \"\$@\"\n");
    chmod("{$bin}/timeout", 0755);
    $command = TimeLimit::command(7, ['printf', '%s', 'a b; $(c)']);

    $result = Process::env(['PATH' => "{$bin}:" . getenv('PATH')])->run($command);

    expect($result->output())->toBe('a b; $(c)')
        ->and(file_get_contents("{$this->tempDir}/timeout.args"))->toBe("--kill-after=3\n7\nprintf\n%s\na b; \$(c)\n");
});

it('ends with 198 only when timeout stopped the command at its limit', function (int $code, int $sleep, int $expected) {
    if ($sleep === 0 && trim(Process::run(['bash', '-c', 'echo "${EPOCHREALTIME}"'])->output()) === '') {
        $this->markTestSkipped('This bash has no EPOCHREALTIME, so a clock tick can look like the limit here.');
    }

    $bin = "{$this->tempDir}/bin";
    mkdir($bin);
    file_put_contents("{$bin}/timeout", "#!/bin/sh\nsleep {$sleep}\nexit {$code}\n");
    chmod("{$bin}/timeout", 0755);

    $result = Process::env(['PATH' => "{$bin}:" . getenv('PATH')])->run(TimeLimit::command(1, ['true']));

    expect($result->exitCode())->toBe($expected);
})->with([[124, 0, 124], [124, 1, 198], [137, 2, 198], [3, 2, 3]]);

it('never reports a timeout for a command that stops at once, however the clock ticks', function () {
    if (trim(Process::run(['bash', '-c', 'echo "${EPOCHREALTIME}"'])->output()) === '') {
        $this->markTestSkipped('This bash has no EPOCHREALTIME, so only whole seconds can be compared here.');
    }

    $bin = "{$this->tempDir}/bin";
    mkdir($bin);
    file_put_contents("{$bin}/timeout", "#!/bin/sh\nexit 124\n");
    chmod("{$bin}/timeout", 0755);

    foreach (range(1, 20) as $run) {
        expect(Process::env(['PATH' => "{$bin}:" . getenv('PATH')])->run(TimeLimit::command(1, ['true']))->exitCode())->toBe(124);
    }
});

it('ends a slow git at the limit inside the sandbox and leaves no directory and no process', function () {
    if (trim(Process::run(['bash', '-c', 'command -v timeout'])->output()) === '') {
        $this->markTestSkipped('GNU timeout is not installed here, so the limit inside the sandbox cannot run.');
    }

    $temporary = "{$this->tempDir}/tmp";
    $bin = "{$this->tempDir}/bin";
    mkdir($temporary);
    mkdir($bin);
    $realGit = trim(Process::run(['bash', '-c', 'command -v git'])->output());
    file_put_contents("{$bin}/git", "#!/bin/sh\ncase \" \$* \" in *\" add \"*) echo \$\$ > {$this->tempDir}/slow.pid; exec sleep 60 ;; esac\nexec {$realGit} \"\$@\"\n");
    chmod("{$bin}/git", 0755);

    $result = Process::path($this->git->workspace)->env(['TMPDIR' => $temporary, 'PATH' => "{$bin}:" . getenv('PATH')])
        ->run(TimeLimit::command(2, ['bash', '-c', CodeFingerprint::SCRIPT, 'yak-fingerprint', '.']));
    waitUntilFingerprintCleanedUp($temporary, (int) trim((string) file_get_contents("{$this->tempDir}/slow.pid")));

    expect($result->exitCode())->toBe(TimeLimit::TIMED_OUT)
        ->and(glob("{$temporary}/yak-fingerprint.*"))->toBe([])
        ->and(posix_kill((int) trim((string) file_get_contents("{$this->tempDir}/slow.pid")), 0))->toBeFalse();
});

it('gives null when git does not take settings from the environment, even when the repository already holds the same values', function () {
    $bin = "{$this->tempDir}/bin";
    $marker = "{$this->tempDir}/marker";
    mkdir($bin);
    $realGit = trim(Process::run(['bash', '-c', 'command -v git'])->output());
    file_put_contents("{$bin}/git", "#!/bin/sh\nunset GIT_CONFIG_COUNT\nexec {$realGit} \"\$@\"\n");
    chmod("{$bin}/git", 0755);
    $workspace = $this->git->workspace;
    Process::path($workspace)->run(['git', 'config', 'core.splitIndex', 'false'])->throw();
    Process::path($workspace)->run(['git', 'config', 'filter.mark.clean', "touch {$marker}; cat"])->throw();
    file_put_contents("{$workspace}/.gitattributes", "*.dat filter=mark\n");
    file_put_contents("{$workspace}/a.dat", "one\n");
    $result = Process::path($workspace)->env(['TMPDIR' => $this->tempDir, 'PATH' => "{$bin}:" . getenv('PATH')])->run(['bash', '-c', CodeFingerprint::SCRIPT, 'yak-fingerprint', '.']);

    expect($result->exitCode())->toBe(1)->and($result->output())->toBe('')->and(file_exists($marker))->toBeFalse();
});

it('leaves the response without a value when the fingerprint gave null, whatever another one stored meanwhile', function () {
    Queue::fake();
    $thread = apiThread();
    $this->mock(ApiTestKey::class)->shouldReceive('allStored')->andReturn([]);
    $this->mock(SandboxCurl::class)->shouldReceive('send')->once()->andReturn(answered());
    $this->mock(CodeFingerprint::class)->shouldReceive('take')->once()->andReturnUsing(function (Thread $given) {
        Thread::query()->whereKey($given->id)->update(['code_fingerprint' => str_repeat('a', 64)]);

        return null;
    });
    $response = apiRow($thread, ApiResponseState::Queued, ['key_label' => null]);

    (new SendApiRequestJob($response->id))->handle(app(ApiRequests::class));

    expect($response->fresh())->state->toBe(ApiResponseState::Answered)
        ->and($response->fresh()->code_fingerprint)->toBeNull();
});

it('queues a second fingerprint job while the first runs and waits longer for the lock', function () {
    expect(new FingerprintThreadCodeJob(1))->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and(FingerprintThreadCodeJob::LOCK_WAIT_SECONDS)->toBeGreaterThan(CodeFingerprint::TIMEOUT_SECONDS + TimeLimit::HOST_RESERVE_SECONDS)
        ->and((new FingerprintThreadCodeJob(1))->timeout)->toBeGreaterThan(FingerprintThreadCodeJob::LOCK_WAIT_SECONDS + CodeFingerprint::TIMEOUT_SECONDS + TimeLimit::HOST_RESERVE_SECONDS);

    $fingerprint = Mockery::mock(CodeFingerprint::class);
    $fingerprint->shouldReceive('take')->once()->with(Mockery::type(Thread::class), FingerprintThreadCodeJob::LOCK_WAIT_SECONDS);
    (new FingerprintThreadCodeJob($this->thread->id))->handle($fingerprint);
});

it('stamps the response before a send and sends on when git fails', function () {
    Queue::fake();
    $thread = apiThread();
    $fake = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $fake);
    $fake->queueExecResult(Process::result(errorOutput: 'fatal', exitCode: 128));
    $this->mock(ApiTestKey::class)->shouldReceive('allStored')->andReturn([]);
    $this->mock(SandboxCurl::class)->shouldReceive('send')->once()->andReturn(answered());
    $response = apiRow($thread, ApiResponseState::Queued, ['key_label' => null]);

    (new SendApiRequestJob($response->id))->handle(app(ApiRequests::class));

    expect($response->fresh())->state->toBe(ApiResponseState::Answered)
        ->and($response->fresh()->code_fingerprint)->toBeNull();
});

/**
 * Waits until the stopped script removed its directory and its slow git ended, or five seconds passed. A busy machine
 * runs the cleanup trap later than an idle one.
 */
function waitUntilFingerprintCleanedUp(string $temporary, int $slowPid): void
{
    $deadline = microtime(true) + 5;

    while ((glob("{$temporary}/yak-fingerprint.*") !== [] || posix_kill($slowPid, 0)) && microtime(true) < $deadline) {
        usleep(50000);
    }
}

function cardEvents(Thread $thread): array
{
    return DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'api_requests.card')->orderBy('sequence')->pluck('payload')->map(fn (string $payload): array => json_decode($payload, true))->all();
}

it('draws the card again as stale when the code changes after a kept send', function () {
    $workspace = $this->git->workspace;
    $first = ($this->take)();
    $request = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id]);
    ThreadApiResponse::factory()->create(['thread_api_request_id' => $request->id, 'sent_by' => ApiRequestSender::Yak, 'expected_status' => 200, 'code_fingerprint' => $first]);

    ($this->take)();
    expect(cardEvents($this->thread))->toBe([]);

    file_put_contents("{$workspace}/README.md", "edited\n");
    $second = ($this->take)();
    $cards = cardEvents($this->thread);

    expect($cards)->toHaveCount(1)
        ->and($cards[0]['isStale'])->toBeTrue()
        ->and($cards[0]['fingerprint'])->toBe($second);

    ($this->take)();
    expect(cardEvents($this->thread))->toHaveCount(1);
});

it('draws no card when the code changes in a thread without requests', function () {
    ($this->take)();
    file_put_contents("{$this->git->workspace}/README.md", "edited\n");
    ($this->take)();

    expect(cardEvents($this->thread))->toBe([]);
});
