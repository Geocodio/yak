<?php

use App\Enums\ApiRequestSender;
use App\Enums\ApiResponseState;
use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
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
    $this->tempDir = sys_get_temp_dir() . '/yak-code-' . uniqid();
    mkdir($this->tempDir, 0777, true);
    $this->git = new LocalGitSandboxManager;
    $this->git->workspace = fingerprintCheckout("{$this->tempDir}/workspace");
    app()->instance(SandboxManager::class, $this->git);
    config(['yak.sandbox.workspace_path' => $this->git->workspace]);
    $this->thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $this->take = fn (): ?string => app(CodeFingerprint::class)->take($this->thread);
    $this->run = fn (string $path, string ...$command): string => trim(Process::path($path)->run($command)->throw()->output());
    $this->checkout = fn (RepositoryRole $role, string $path, array $attributes = []): ThreadRepository => ThreadRepository::factory()
        ->create(['thread_id' => $this->thread->id, 'role' => $role, 'repo' => 'acme/' . uniqid(), 'sandbox_path' => $path, ...$attributes]);
    /** Puts a program of the test's own first on the path. */
    $this->shim = function (string $name, string $script): array {
        is_dir("{$this->tempDir}/bin") || mkdir("{$this->tempDir}/bin");
        file_put_contents("{$this->tempDir}/bin/{$name}", "#!/bin/sh\n{$script}\n");
        chmod("{$this->tempDir}/bin/{$name}", 0755);

        return ['PATH' => "{$this->tempDir}/bin:" . getenv('PATH')];
    };
});

afterEach(fn () => File::deleteDirectory($this->tempDir));

/** A repository without commits and without an index that ignores `ignored.log`. */
function fingerprintCheckout(string $path): string
{
    Process::run(['git', 'init', '-q', '-b', 'main', $path])->throw();
    file_put_contents("{$path}/a.txt", "a\n");
    file_put_contents("{$path}/.gitignore", "ignored.log\n");

    return $path;
}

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

function fingerprintCardEvents(Thread $thread): array
{
    return DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'api_requests.card')->orderBy('sequence')->pluck('payload')->map(fn (string $payload): array => json_decode($payload, true))->all();
}

/** The script of a fingerprint run as the sandbox runs it, with a temporary directory and a path of the test's own. */
function fingerprintScript(string $script = CodeFingerprint::SCRIPT): array
{
    return ['bash', '-c', $script, 'yak-fingerprint', '.'];
}

it('stores a value that changes with an edited, a new and a deleted file and not with an ignored one', function () {
    $workspace = $this->git->workspace;
    $base = ($this->take)();
    file_put_contents("{$workspace}/ignored.log", 'noise');

    expect($base)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and(($this->take)())->toBe($base)
        ->and($this->thread->fresh()->code_fingerprint)->toBe($base);

    file_put_contents("{$workspace}/a.txt", "edited\n");
    $edited = ($this->take)();
    file_put_contents("{$workspace}/new.txt", "new\n");
    $added = ($this->take)();
    unlink("{$workspace}/a.txt");
    $deleted = ($this->take)();

    expect([$edited, $added, $deleted])->each->toBeString()
        ->and(array_unique([$base, $edited, $added, $deleted]))->toHaveCount(4)
        ->and($this->thread->fresh()->code_fingerprint)->toBe($deleted);
});

it('leaves the git directory and the working tree as they were, also with a split index and a lock file', function () {
    $workspace = $this->git->workspace;
    ($this->run)($workspace, 'git', 'config', 'core.splitIndex', 'true');
    ($this->run)($workspace, 'git', 'config', 'splitIndex.maxPercentChange', '1');
    ($this->run)($workspace, 'git', 'add', '-A');
    ($this->run)($workspace, 'git', 'update-index', '--split-index');
    file_put_contents("{$workspace}/untracked.txt", "untracked\n");
    file_put_contents("{$workspace}/.git/index.lock", '');
    $index = file_get_contents("{$workspace}/.git/index");
    $tree = fingerprintTree($workspace);

    expect(($this->take)())->toBeString()
        ->and(file_get_contents("{$workspace}/.git/index"))->toBe($index)
        ->and(fingerprintTree($workspace))->toBe($tree);
});

it('switches off every configured filter, also a required one with spaces, dots and equal signs in its name', function () {
    $workspace = $this->git->workspace;
    $marker = "{$this->tempDir}/marker";
    foreach (['plain', 'my filter.v=2'] as $name) {
        ($this->run)($workspace, 'git', 'config', "filter.{$name}.clean", "touch {$marker}; cat");
        ($this->run)($workspace, 'git', 'config', "filter.{$name}.process", "touch {$marker}; false");
        ($this->run)($workspace, 'git', 'config', "filter.{$name}.required", 'true');
    }
    file_put_contents("{$workspace}/.gitattributes", "*.dat filter=plain\n*.bin filter=my filter.v=2\n");
    file_put_contents("{$workspace}/a.dat", "one\n");
    file_put_contents("{$workspace}/b.bin", "one\n");

    $first = ($this->take)();
    file_put_contents("{$workspace}/a.dat", "two\n");

    expect($first)->toBeString()
        ->and(($this->take)())->toBeString()->not->toBe($first)
        ->and(file_exists($marker))->toBeFalse();
});

it('combines the ready checkouts by their paths, the primary one in place of the working directory', function () {
    $primary = fingerprintCheckout("{$this->tempDir}/primary");
    $one = fingerprintCheckout("{$this->tempDir}/one");
    $two = fingerprintCheckout("{$this->tempDir}/two");
    file_put_contents("{$one}/a.txt", "one\n");
    file_put_contents("{$two}/a.txt", "two\n");
    ($this->checkout)(RepositoryRole::Primary, $primary);
    ($this->checkout)(RepositoryRole::Context, $one);
    ($this->checkout)(RepositoryRole::Context, $two);
    ($this->checkout)(RepositoryRole::Context, "{$this->tempDir}/not-cloned", ['setup_status' => RepositorySetupStatus::Pending]);

    $base = ($this->take)();
    file_put_contents("{$this->git->workspace}/new.txt", "x\n");

    expect($base)->toBeString()
        ->and(($this->take)())->toBe($base)
        ->and(file_exists("{$primary}/.git/index"))->toBeFalse();

    file_put_contents("{$primary}/a.txt", "changed\n");
    $primaryChanged = ($this->take)();
    file_put_contents("{$one}/a.txt", "two\n");
    file_put_contents("{$two}/a.txt", "one\n");
    $swapped = ($this->take)();
    file_put_contents("{$two}/a.txt", "three\n");

    expect(array_unique([$base, $primaryChanged, $swapped, ($this->take)()]))->toHaveCount(4);
});

it('notices a change of the same size made in the moment the index was written', function () {
    $workspace = $this->git->workspace;
    $sameMoment = strtotime('2020-01-01');
    ($this->run)($workspace, 'git', 'config', 'core.trustctime', 'false');
    file_put_contents("{$workspace}/same.txt", "aaaa\n");
    touch("{$workspace}/same.txt", $sameMoment);
    ($this->run)($workspace, 'git', 'add', '-A');
    touch("{$workspace}/.git/index", $sameMoment);
    $first = ($this->take)();
    file_put_contents("{$workspace}/same.txt", "bbbb\n");
    touch("{$workspace}/same.txt", $sameMoment);

    expect(($this->take)())->not->toBe($first);
});

it('follows alternates and gives null for a path it cannot pass on', function () {
    $source = fingerprintCheckout("{$this->tempDir}/source");
    ($this->run)($source, 'git', 'add', '-A');
    ($this->run)($source, 'git', '-c', 'user.name=A', '-c', 'user.email=a@example.com', '-c', 'maintenance.auto=false', 'commit', '-q', '-m', 'one');
    ($this->run)($this->tempDir, 'git', 'clone', '-q', '--shared', $source, "{$this->tempDir}/shared");
    ($this->checkout)(RepositoryRole::Primary, "{$this->tempDir}/shared");
    $alternates = "{$this->tempDir}/shared/.git/objects/info/alternates";

    foreach (["# a comment\n\n../../../source/.git/objects\n", "{$source}/.git/objects"] as $usable) {
        file_put_contents($alternates, $usable);
        expect(($this->take)())->toBeString();
    }

    foreach (["{$source}/.git/objects:/elsewhere\n", "\"{$source}/.git/objects\"\n"] as $unusable) {
        file_put_contents($alternates, $unusable);
        expect(($this->take)())->toBeNull();
    }
});

it('works in a linked worktree and in a repository with a submodule', function () {
    $workspace = $this->git->workspace;
    // Git's automatic maintenance runs detached after a commit, and its lock would change the `.git` tree compared here.
    $identity = ['git', '-c', 'maintenance.auto=false', '-c', 'gc.auto=0', '-c', 'user.name=A', '-c', 'user.email=a@example.com'];
    $inner = fingerprintCheckout("{$this->tempDir}/inner");
    ($this->run)($inner, 'git', 'add', '-A');
    ($this->run)($inner, ...$identity, ...['commit', '-q', '-m', 'inner']);
    ($this->run)($workspace, ...$identity, ...['commit', '-q', '--allow-empty', '-m', 'base']);
    ($this->run)($workspace, 'git', 'worktree', 'add', '-q', "{$this->tempDir}/linked");
    ($this->run)($workspace, ...$identity, ...['-c', 'protocol.file.allow=always', 'submodule', 'add', '-q', $inner, 'sub']);

    $submodule = ($this->take)();
    ($this->run)("{$workspace}/sub", ...$identity, ...['commit', '-q', '--allow-empty', '-m', 'move']);
    $gitDirectory = fingerprintTree("{$workspace}/.git");

    expect($submodule)->toBeString()
        ->and(($this->take)())->toBeString()->not->toBe($submodule)
        ->and(fingerprintTree("{$workspace}/.git"))->toBe($gitDirectory);

    ($this->checkout)(RepositoryRole::Primary, "{$this->tempDir}/linked");
    $linked = ($this->take)();
    file_put_contents("{$this->tempDir}/linked/new.txt", "x\n");

    expect($linked)->toBeString()
        ->and(($this->take)())->not->toBe($linked);
});

it('gives null for a failing git and keeps the stored value', function (int $exitCode, string $output) {
    $this->thread->forceFill(['code_fingerprint' => 'kept'])->save();
    $fake = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $fake);
    $fake->queueExecResult(Process::result(output: $output, exitCode: $exitCode));

    expect(($this->take)())->toBeNull()
        ->and($this->thread->fresh()->code_fingerprint)->toBe('kept');
})->with(['a failed command' => [128, str_repeat('a', 40)], 'no tree id' => [0, 'not a tree id']]);

it('runs under the limit inside the sandbox and gives the host a little longer', function () {
    $fake = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $fake);
    $fake->queueExecResult(Process::result(output: str_repeat('a', 40)));

    ($this->take)();
    $call = $fake->calls[0]['arguments'];

    expect($fake->calls)->toHaveCount(1)
        ->and($call['command'])->toBe(TimeLimit::command(20, fingerprintScript()))
        ->and($call['timeout'])->toBe(TimeLimit::hostSeconds(20));
});

it('publishes one change for a value that differs from the stored one, only when the thread has requests', function () {
    $publisher = $this->mock(ThreadEventPublisher::class);
    $publisher->shouldReceive('append')->once()->withArgs(fn (int $id, string $type, array $data, bool $isStored = true): bool => $id === $this->thread->id && $type === 'api_requests.changed' && ! $isStored);

    $request = ThreadApiRequest::factory()->create(['thread_id' => $this->thread->id]);
    ($this->take)();
    $request->delete();
    file_put_contents("{$this->git->workspace}/new.txt", "x\n");
    ($this->take)();
    ThreadApiRequest::factory()->create(['thread_id' => $this->thread->id]);
    ($this->take)();
    file_put_contents("{$this->git->workspace}/new.txt", "y\n");
    ($this->take)();
    ($this->take)();
});

it('draws the card again as stale when the code changes after a kept send', function () {
    $first = ($this->take)();
    $request = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id]);
    ThreadApiResponse::factory()->create(['thread_api_request_id' => $request->id, 'sent_by' => ApiRequestSender::Yak, 'expected_status' => 200, 'code_fingerprint' => $first]);

    ($this->take)();
    expect(fingerprintCardEvents($this->thread))->toBe([]);

    file_put_contents("{$this->git->workspace}/a.txt", "edited\n");
    $second = ($this->take)();
    ($this->take)();
    $cards = fingerprintCardEvents($this->thread);

    expect($cards)->toHaveCount(1)
        ->and($cards[0])->toMatchArray(['isStale' => true, 'fingerprint' => $second]);
});

it('gives null while another fingerprint of the thread runs and releases its own lock', function () {
    $this->thread->forceFill(['code_fingerprint' => 'kept'])->save();
    $lock = Cache::lock("code-fingerprint:{$this->thread->id}", 60);
    expect($lock->get())->toBeTrue();
    $impatient = new CodeFingerprint($this->git, app(ApiRequests::class), app(ApiRequestCards::class), 1);

    expect($impatient->take($this->thread))->toBeNull()
        ->and($this->thread->fresh()->code_fingerprint)->toBe('kept');

    $lock->release();

    expect($impatient->take($this->thread))->toBeString()
        ->and(Cache::lock("code-fingerprint:{$this->thread->id}", 5)->get())->toBeTrue();
});

it('queues a fingerprint job at the end of a turn only for a thread with API requests', function (bool $hasRequests, string $event, string $handler, TurnState $state) {
    Queue::fake();
    if ($hasRequests) {
        ThreadApiRequest::factory()->create(['thread_id' => $this->thread->id]);
    }
    // A failed capture of the diff does not stop the fingerprint.
    $this->mock(ThreadDiffCapture::class)->shouldReceive('capture')->once()->andReturn(null);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => $state]);

    app(CaptureThreadDiff::class)->{$handler}(new $event($run));

    $hasRequests
        ? Queue::assertPushedOn('yak-api-requests', FingerprintThreadCodeJob::class, fn (FingerprintThreadCodeJob $job): bool => $job->threadId === $this->thread->id && $job->tries === 1)
        : Queue::assertNothingPushed();
})->with([
    'a failed turn' => [true, TurnFailed::class, 'handleFailed', TurnState::Failed],
    'a completed turn' => [true, TurnCompleted::class, 'handleCompleted', TurnState::Completed],
    'no requests' => [false, TurnCompleted::class, 'handleCompleted', TurnState::Completed],
]);

it('takes the fingerprint in the job, waiting longer for the lock, and never wakes a sandbox', function () {
    $job = new FingerprintThreadCodeJob($this->thread->id);

    expect($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and(FingerprintThreadCodeJob::LOCK_WAIT_SECONDS)->toBeGreaterThan(CodeFingerprint::TIMEOUT_SECONDS + TimeLimit::HOST_RESERVE_SECONDS)
        ->and($job->timeout)->toBeGreaterThan(FingerprintThreadCodeJob::LOCK_WAIT_SECONDS + CodeFingerprint::TIMEOUT_SECONDS + TimeLimit::HOST_RESERVE_SECONDS);

    $fingerprint = Mockery::mock(CodeFingerprint::class);
    $fingerprint->shouldReceive('take')->once()->with(Mockery::on(fn (Thread $given): bool => $given->is($this->thread)), FingerprintThreadCodeJob::LOCK_WAIT_SECONDS)->andThrow(new RuntimeException('boom'));
    $job->handle($fingerprint);

    $stopped = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Stopped]);
    (new FingerprintThreadCodeJob($stopped->id))->handle($fingerprint);
    (new FingerprintThreadCodeJob(0))->handle($fingerprint);
});

it('sends on without a value on the response when the fingerprint fails, whatever another one stored meanwhile', function () {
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

it('removes the temporary directory of a killed run after an hour and keeps a fresh one', function () {
    $temporary = "{$this->tempDir}/tmp";
    mkdir("{$temporary}/yak-fingerprint.old", 0777, true);
    mkdir("{$temporary}/yak-fingerprint.new");
    touch("{$temporary}/yak-fingerprint.old", strtotime('2020-01-01'));

    Process::path($this->git->workspace)->env(['TMPDIR' => $temporary])->run(fingerprintScript())->throw();

    expect(glob("{$temporary}/yak-fingerprint.*"))->toBe(["{$temporary}/yak-fingerprint.new"]);
});

it('stops git and leaves nothing behind when the script is terminated', function (string $signal) {
    mkdir("{$this->tempDir}/tmp");
    $realGit = trim(Process::run(['bash', '-c', 'command -v git'])->output());
    $pidFile = "{$this->tempDir}/slow.pid";
    // The rename makes the file appear with the process id already in it.
    $environment = ($this->shim)('git', "case \" \$* \" in *\" add \"*) echo \$\$ > {$pidFile}.new; mv {$pidFile}.new {$pidFile}; exec sleep 30 ;; esac\nexec {$realGit} \"\$@\"");
    $driver = <<<'BASH'
bash -c "$1" yak-fingerprint . & script=$!
for _ in $(seq 500); do [ -f "$2" ] && break; sleep 0.01; done
read -r slow < "$2"
ls -d "$TMPDIR"/yak-fingerprint.* | wc -l
kill -s "$3" "$script"
wait "$script"
kill -0 "$slow" 2>/dev/null && echo alive
ls -d "$TMPDIR"/yak-fingerprint.* 2>/dev/null | wc -l
BASH;

    // A git that is not stopped would keep the script waiting past this timeout.
    $output = Process::path($this->git->workspace)->timeout(10)->env([...$environment, 'TMPDIR' => "{$this->tempDir}/tmp"])
        ->run(['bash', '-c', $driver, 'driver', CodeFingerprint::SCRIPT, $pidFile, $signal])->output();

    expect(preg_split('/\s+/', trim($output)))->toBe(['1', '0']);
})->with(['TERM', 'HUP']);

it('leaves nothing behind when a signal arrives as the cleanup starts', function () {
    mkdir("{$this->tempDir}/tmp");
    $script = str_replace("cleanup() {\n", "cleanup() {\n  [ -n \"\$signalled\" ] || { signalled=1; kill -TERM \$\$; }\n", CodeFingerprint::SCRIPT, $replaced);

    $result = Process::path($this->git->workspace)->env(['TMPDIR' => "{$this->tempDir}/tmp"])->run(fingerprintScript($script));

    expect($replaced)->toBe(1)
        ->and($result->exitCode())->toBe(143)
        ->and(glob("{$this->tempDir}/tmp/yak-fingerprint.*"))->toBe([]);
});

it('gives null when git does not take settings from the environment, also when the repository holds the same values', function () {
    $marker = "{$this->tempDir}/marker";
    $realGit = trim(Process::run(['bash', '-c', 'command -v git'])->output());
    $environment = ($this->shim)('git', "unset GIT_CONFIG_COUNT\nexec {$realGit} \"\$@\"");
    $workspace = $this->git->workspace;
    ($this->run)($workspace, 'git', 'config', 'core.splitIndex', 'false');
    ($this->run)($workspace, 'git', 'config', 'filter.mark.clean', "touch {$marker}; cat");
    file_put_contents("{$workspace}/.gitattributes", "*.dat filter=mark\n");
    file_put_contents("{$workspace}/a.dat", "one\n");

    $result = Process::path($workspace)->env([...$environment, 'TMPDIR' => $this->tempDir])->run(fingerprintScript());

    expect($result->exitCode())->toBe(1)
        ->and($result->output())->toBe('')
        ->and(file_exists($marker))->toBeFalse();
});

it('hands the limit and the command to timeout as arguments', function () {
    $environment = ($this->shim)('timeout', "printf '%s\\n' \"\$@\" > {$this->tempDir}/timeout.args\nshift 2\nexec \"\$@\"");

    $result = Process::env($environment)->run(TimeLimit::command(7, ['printf', '%s', 'a b; $(c)']));

    expect($result->output())->toBe('a b; $(c)')
        ->and(file_get_contents("{$this->tempDir}/timeout.args"))->toBe("--kill-after=3\n7\nprintf\n%s\na b; \$(c)\n");
});

// A limit of 0 seconds has always passed, so no test waits for it.
it('ends with 198 only when timeout stopped the command at its limit', function (int $seconds, int $code, int $expected) {
    $environment = ($this->shim)('timeout', "exit {$code}");

    expect(Process::env($environment)->run(TimeLimit::command($seconds, ['true']))->exitCode())->toBe($expected);
})->with([
    'its own 124 before the limit' => [30, 124, 124],
    'killed before the limit' => [30, 137, 137],
    'stopped at the limit' => [0, 124, 198],
    'killed at the limit' => [0, 137, 198],
    'another code after the limit' => [0, 3, 3],
]);

it('ends a slow git at the limit inside the sandbox and leaves no directory and no process', function () {
    mkdir("{$this->tempDir}/tmp");
    [$realGit, $realTimeout] = explode("\n", trim(Process::run(['bash', '-c', 'command -v git; command -v timeout'])->output()));
    ($this->shim)('git', "case \" \$* \" in *\" add \"*) echo \$\$ > {$this->tempDir}/slow.pid; exec sleep 30 ;; esac\nexec {$realGit} \"\$@\"");
    // The real timeout with a shorter limit than whole seconds allow.
    $environment = ($this->shim)('timeout', "shift 2\nexec {$realTimeout} --kill-after=3 0.6 \"\$@\"");

    $result = Process::path($this->git->workspace)->env([...$environment, 'TMPDIR' => "{$this->tempDir}/tmp"])
        ->run(TimeLimit::command(0, fingerprintScript()));

    expect($result->exitCode())->toBe(TimeLimit::TIMED_OUT)
        ->and(glob("{$this->tempDir}/tmp/yak-fingerprint.*"))->toBe([])
        ->and(posix_kill((int) file_get_contents("{$this->tempDir}/slow.pid"), 0))->toBeFalse();
});
