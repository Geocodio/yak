<?php

use App\Enums\ApiResponseState;
use App\Enums\RepositoryRole;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Jobs\Threads\SendApiRequestJob;
use App\Listeners\CaptureThreadDiff;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadRepository;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Api\ApiTestKey;
use App\Services\Threads\Api\CodeFingerprint;
use App\Services\Threads\Api\SandboxCurl;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadDiffCapture;
use App\Services\Threads\ThreadEventPublisher;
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

it('updates the thread at the end of a turn that has API requests', function () {
    ThreadApiRequest::factory()->create(['thread_id' => $this->thread->id]);
    $this->mock(ThreadDiffCapture::class)->shouldReceive('capture')->once()->andReturn(null);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);

    app(CaptureThreadDiff::class)->handleCompleted(new TurnCompleted($run));

    expect($this->thread->fresh()->code_fingerprint)->toMatch('/\A[0-9a-f]{64}\z/');
});

it('runs no git for the fingerprint at the end of a turn without API requests', function () {
    $this->mock(ThreadDiffCapture::class)->shouldReceive('capture')->once()->andReturn(null);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);

    app(CaptureThreadDiff::class)->handleCompleted(new TurnCompleted($run));

    expect($this->thread->fresh()->code_fingerprint)->toBeNull()
        ->and(array_filter($this->git->calls, fn (array $call): bool => in_array('yak-fingerprint', $call['arguments']['command'] ?? [], true)))->toBe([]);
});

it('keeps the diff capture going when the fingerprint throws', function () {
    ThreadApiRequest::factory()->create(['thread_id' => $this->thread->id]);
    $this->mock(ThreadDiffCapture::class)->shouldReceive('capture')->once()->andReturn(null);
    $this->mock(CodeFingerprint::class)->shouldReceive('take')->andThrow(new RuntimeException('boom'));
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);

    app(CaptureThreadDiff::class)->handleCompleted(new TurnCompleted($run));

    expect(true)->toBeTrue();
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
