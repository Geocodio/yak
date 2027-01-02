<?php

use App\Enums\DiffFileStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Exceptions\SandboxCommandFailed;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\ContractFixture;

beforeEach(function () {
    config(['yak.sandbox.workspace_path' => '/workspace']);
    $user = User::factory()->create(['name' => 'Test person']);
    $this->thread = privateThreadOf($user, ['repo' => 'example/api', 'sandbox_container' => 'yak-thread-7', 'sandbox_state' => ThreadSandboxState::Running]);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'example/api']);
    $this->sandboxes = app(SandboxManager::class);
    $headers = phoneHeadersFor($user);
    $this->files = fn (string $query) => $this->getJson(appThreadPath($this->thread, '/files' . $query), $headers);
    $this->answer = fn (string $output = '', int $exitCode = 0) => $this->sandboxes->queueExecResult(Process::result($output, '', $exitCode));
});

it('lists the repository root with change markers, and a sandbox folder without them', function () {
    $diff = ThreadDiff::factory()->for($this->thread)->create(['files_count' => 2]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'src/Importer.php', 'status' => DiffFileStatus::Modified]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'tests/ImporterTest.php', 'status' => DiffFileStatus::Added]);
    ($this->answer)("d\t0\tsrc\0f\t1532\tREADME.md\0f\t310\tcomposer.json\0");

    $response = ($this->files)('?scope=repo')->assertOk();

    expect($response->json('entries.*.name'))->toBe(['src', 'composer.json', 'README.md'])
        ->and($response->json('root'))->toBe('/workspace')
        ->and($response->json('state'))->toBe('ready')
        ->and($response->json('changedPaths'))->toBe(['src/Importer.php', 'tests/ImporterTest.php'])
        ->and($response->json('addedPaths'))->toBe(['tests/ImporterTest.php'])
        ->and($response->json('truncated'))->toBeFalse();
    ContractFixture::assertMatches('app', 'thread-files', $response->json());

    ($this->answer)("f\t5\tnotes.txt\0");
    ($this->files)('?scope=sandbox&path=/home/yak')->assertOk()
        ->assertJsonPath('root', '/home/yak')
        ->assertJsonPath('entries.0.name', 'notes.txt')
        ->assertJsonPath('changedPaths', [])
        ->assertJsonPath('addedPaths', []);
});

it('lists a missing, a cut and an empty folder, and says when the sandbox does not answer', function () {
    ($this->answer)('', 4);
    ($this->files)('?scope=repo&path=missing')->assertNotFound()->assertJsonPath('error', 'not_found');

    config(['yak.files.tree_limit' => 2]);
    ($this->answer)("f\t1\ta\0f\t1\tb\0f\t1\tc\0");
    ($this->files)('?scope=repo')->assertOk()->assertJsonPath('truncated', true)->assertJsonCount(2, 'entries');

    ($this->files)('?scope=repo')->assertOk()->assertJsonPath('entries', [])->assertJsonPath('truncated', false);

    $this->sandboxes->queueExecResult(new SandboxCommandFailed('timed out'));
    ($this->files)('?scope=repo')->assertStatus(503)->assertJsonPath('error', 'unavailable');
});

it('says the sandbox waits for a slot and queues the wake', function () {
    Queue::fake();
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Stopped, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox]);

    $response = ($this->files)('?scope=repo')->assertStatus(409)->assertExactJson([
        'error' => 'sandbox_unavailable',
        'message' => 'The sandbox is waiting for a free slot.',
        'details' => ['state' => 'waking', 'canRestore' => false, 'waitingForSlot' => true, 'restoring' => false],
    ]);

    Queue::assertPushed(WakeThreadSandboxJob::class, fn (WakeThreadSandboxJob $job): bool => $job->threadId === $this->thread->id);
    ContractFixture::assertMatches('app', 'error-sandbox-unavailable', $response->json());
});

it('answers why the sandbox cannot serve files without running a command', function () {
    $unavailable = function (array $attributes, string $message, array $details): void {
        $this->thread->forceFill($attributes)->save();

        ($this->files)('?scope=repo')->assertStatus(409)->assertExactJson(['error' => 'sandbox_unavailable', 'message' => $message, 'details' => $details]);
    };
    $details = fn (string $state, bool $canRestore = false, bool $restoring = false): array => ['state' => $state, 'canRestore' => $canRestore, 'waitingForSlot' => false, 'restoring' => $restoring];

    $unavailable(['sandbox_state' => ThreadSandboxState::Starting], 'The sandbox is being restored.', $details('waking', restoring: true));
    $unavailable(['sandbox_state' => ThreadSandboxState::None, 'sandbox_container' => null], 'The sandbox is not created yet.', $details('destroyed'));
    ($this->files)('/search?scope=repo&q=a')->assertStatus(409)->assertJsonPath('details.state', 'destroyed');
    $unavailable(['sandbox_state' => ThreadSandboxState::Destroyed], 'The sandbox was removed.', $details('destroyed', canRestore: true));
    ($this->files)('/search?scope=repo&q=a')->assertStatus(409)->assertJsonPath('error', 'sandbox_unavailable')->assertJsonPath('details.state', 'destroyed');
    $unavailable(['status' => ThreadStatus::Closed, 'closed_at' => now()], 'This thread is closed, so its sandbox is gone.', $details('closed_destroyed'));
    $unavailable(['owner_side' => ThreadOwnerSide::Device], 'This thread runs on a computer, so its files are there.', $details('on_device'));

    expect($this->sandboxes->calls)->toBe([]);
});

it('refuses a bad folder, path or query before running anything', function () {
    foreach ([
        '?scope=repository' => 'scope',
        '?path=src' => 'scope',
        '?scope=repo&path=../etc' => 'path',
        '?scope=repo&path=src%00x' => 'path',
        '?scope=repo&path=' . str_repeat('a', 1025) => 'path',
        '/content?scope=repo' => 'path',
        '/content?scope=repo&path=../etc/passwd' => 'path',
        '/content?scope=repo&path=' . str_repeat('a', 1025) => 'path',
        '/search?scope=sandbox&q=a' => 'scope',
        '/search?scope=repo&q=' => 'q',
        '/search?scope=repo&q=a%09b' => 'q',
        '/search?scope=repo&q=' . str_repeat('a', 201) => 'q',
    ] as $query => $field) {
        ($this->files)($query)->assertStatus(422)->assertJsonPath('error', 'validation_failed')->assertJsonStructure(['details' => ['errors' => [$field]]]);
    }

    expect($this->sandboxes->calls)->toBe([]);
});

it('finds files by path', function () {
    ($this->answer)("src/Importer.php\0");

    $response = ($this->files)('/search?scope=repo&q=importer')->assertOk()->assertExactJson([
        'state' => 'ready',
        'matches' => [['name' => 'Importer.php', 'path' => 'src/Importer.php']],
        'truncated' => false,
    ]);

    ContractFixture::assertMatches('app', 'thread-files-search', $response->json());
});

it('caps the matches at 100', function () {
    ($this->answer)(implode('', array_map(fn (int $number): string => "src/file-{$number}.php\0", range(1, 101))));

    ($this->files)('/search?scope=repo&q=file')->assertOk()->assertJsonCount(100, 'matches')->assertJsonPath('truncated', true);
});

it('passes the query as one escaped fixed string', function () {
    ($this->files)('/search?scope=repo&q=' . urlencode("a'\$(x)"))->assertOk()->assertExactJson(['state' => 'ready', 'matches' => [], 'truncated' => false]);

    expect(collect($this->sandboxes->calls)->last()['arguments']['command'][2])
        ->toContain('grep -z -i -F -e ' . escapeshellarg("a'\$(x)"))
        ->toContain('head -z -n 101')
        ->toContain('${PIPESTATUS[@]}')
        ->toContain('case ${codes[0]} in 0|141) ;; *) exit 2;; esac');
});

it('answers the refusals of a search command', function () {
    foreach ([3 => 422, 4 => 404, 2 => 503] as $exitCode => $status) {
        ($this->answer)('', $exitCode);
        ($this->files)('/search?scope=repo&q=a')->assertStatus($status);
    }

    $this->sandboxes->queueExecResult(new SandboxCommandFailed('timed out'));
    ($this->files)('/search?scope=repo&q=a')->assertStatus(503)->assertJsonPath('error', 'unavailable');
});

it('keeps the file routes off the device budget', function () {
    [$device] = phoneWithHeaders();
    $request = Request::create('/api/app/v1/threads/d0e515ef/files');
    $request->attributes->set('device', $device);

    expect(RateLimiter::limiter('app-device')($request))->toBeInstanceOf(Limit::class)
        ->and(RateLimiter::limiter('app-device')($request)->maxAttempts)->toBe(PHP_INT_MAX);

    $limit = RateLimiter::limiter('app-files')($request);
    expect([$limit->maxAttempts, $limit->key, $limit->decaySeconds])->toBe([1200, 'files:' . $device->id, 60]);
});
