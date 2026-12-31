<?php

use App\Enums\RunnerState;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Exceptions\SandboxCommandFailed;
use App\Models\ThreadFileEdit;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\SteeringDelivery;
use Illuminate\Support\Facades\Process;
use Tests\Support\ContractFixture;

const PHONE_FILE_OLD = "<?php\n\nclass Importer {}\n";

const PHONE_FILE_NEW = "<?php\n\nfinal class Importer {}\n";

beforeEach(function () {
    config(['yak.sandbox.workspace_path' => '/workspace']);
    $user = User::factory()->create(['name' => 'Test person']);
    $this->thread = privateThreadOf($user, ['repo' => 'example/api', 'sandbox_container' => 'yak-thread-7', 'sandbox_state' => ThreadSandboxState::Running]);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'example/api']);
    $this->mock(SteeringDelivery::class)->shouldReceive('deliver')->andReturn(true);
    $this->sandboxes = app(SandboxManager::class);
    $headers = phoneHeadersFor($user);
    $path = appThreadPath($this->thread, '/files/content');

    $this->read = fn (string $query = 'scope=repo&path=src/Importer.php') => $this->getJson("{$path}?{$query}", $headers);
    $this->save = fn (array $overrides = []) => $this->putJson($path, ['scope' => 'repo', 'path' => 'src/Importer.php', 'content' => PHONE_FILE_NEW, 'base_sha256' => hash('sha256', PHONE_FILE_OLD), ...$overrides], $headers);
    /** The answer of the read command for a file with these bytes. */
    $this->onDisk = fn (string $bytes, ?int $size = null, ?string $head = null) => $this->sandboxes->queueExecResult(Process::result(($size ?? strlen($bytes)) . "\n" . base64_encode($bytes) . "\n" . ($head === null ? '-' : base64_encode($head)) . "\n"));
    $this->exit = fn (int $code = 0) => $this->sandboxes->queueExecResult(Process::result('', '', $code));
    $this->writes = fn (): int => count(array_filter($this->sandboxes->calls, fn (array $call): bool => str_contains((string) ($call['arguments']['command'][2] ?? ''), 'base64 -d')));
});

it('returns a text file with its hash and committed version', function () {
    ($this->onDisk)(PHONE_FILE_NEW, head: PHONE_FILE_OLD);

    $response = ($this->read)()->assertOk();

    expect($response->json('sha256'))->toBe(hash('sha256', PHONE_FILE_NEW))
        ->and($response->json('content'))->toBe(PHONE_FILE_NEW)
        ->and($response->json('headContent'))->toBe(PHONE_FILE_OLD)
        ->and($response->json('language'))->toBe('php')
        ->and($response->json('state'))->toBe('ready')
        ->and($response->json('canEdit'))->toBeTrue();
    ContractFixture::assertMatches('app', 'thread-file', $response->json());
});

it('returns a binary file without content', function () {
    ($this->onDisk)("PNG\0data");

    $response = ($this->read)('scope=repo&path=public/logo.png')->assertOk()
        ->assertJsonPath('isBinary', true)
        ->assertJsonPath('content', null)
        ->assertJsonPath('headContent', null)
        ->assertJsonPath('canEdit', false);

    ContractFixture::assertMatches('app', 'thread-file-binary', $response->json());
});

it('never returns a too large file as text', function () {
    ($this->onDisk)(str_repeat('a', 1_000_001), 2_000_000);

    ($this->read)('scope=repo&path=dump.sql')->assertOk()
        ->assertJsonPath('isTooLarge', true)
        ->assertJsonPath('content', null)
        ->assertJsonPath('canEdit', false);
});

it('offers an edit in the home folder and not in a system folder', function () {
    ($this->onDisk)("hello\n");
    ($this->read)('scope=sandbox&path=/home/yak/notes.txt')->assertOk()->assertJsonPath('canEdit', true);

    ($this->onDisk)("hello\n");
    ($this->read)('scope=sandbox&path=/etc/hosts')->assertOk()->assertJsonPath('canEdit', false);
});

it('answers a missing file and a sandbox that does not answer', function () {
    ($this->exit)(4);
    ($this->read)()->assertNotFound()->assertJsonPath('error', 'not_found');

    $this->sandboxes->queueExecResult(new SandboxCommandFailed('timed out'));
    ($this->read)()->assertStatus(503)->assertJsonPath('error', 'unavailable');
});

it('saves a file once, also when the lost response makes the app send it again', function () {
    YakTask::factory()->create(['thread_id' => $this->thread->id]);
    ($this->onDisk)(PHONE_FILE_OLD);
    ($this->exit)();
    ($this->onDisk)(PHONE_FILE_NEW);

    $response = ($this->save)()->assertOk()
        ->assertJsonPath('state', 'saved')
        ->assertJsonPath('file.sha256', hash('sha256', PHONE_FILE_NEW))
        ->assertJsonPath('working', false);
    ContractFixture::assertMatches('app', 'thread-file-saved', $response->json());
    // Claude is told about the edit.
    expect(ThreadFileEdit::query()->sole()->pending_steering_message_id)->not->toBeNull();

    ($this->onDisk)(PHONE_FILE_NEW);
    ($this->save)()->assertStatus(409)
        ->assertJsonPath('error', 'file_conflict')
        ->assertJsonPath('details.file.sha256', hash('sha256', PHONE_FILE_NEW));

    $this->thread->update(['runner_state' => RunnerState::Busy]);
    ($this->onDisk)(PHONE_FILE_NEW);
    ($this->save)(['overwrite' => true])->assertOk()
        ->assertJsonPath('state', 'saved')
        ->assertJsonPath('file.sha256', hash('sha256', PHONE_FILE_NEW))
        ->assertJsonPath('working', true);

    expect(($this->writes)())->toBe(1)->and(ThreadFileEdit::query()->count())->toBe(1);
});

it('answers a conflict with the file on disk and writes nothing', function () {
    ($this->onDisk)("<?php\n\nclass Importer { /* changed */ }\n");

    $response = ($this->save)()->assertStatus(409)
        ->assertJsonPath('error', 'file_conflict')
        ->assertJsonPath('message', 'The file changed since you opened it.')
        ->assertJsonPath('details.state', 'conflict');
    ContractFixture::assertMatches('app', 'error-file-conflict', $response->json());

    ($this->exit)(4);
    ($this->save)()->assertStatus(409)->assertJsonPath('error', 'file_conflict')->assertJsonPath('details.file', null);

    expect(($this->writes)())->toBe(0)->and(ThreadFileEdit::query()->count())->toBe(0);
});

it('creates a new file from an empty base', function () {
    YakTask::factory()->create(['thread_id' => $this->thread->id]);
    ($this->exit)(4);
    ($this->exit)();
    ($this->onDisk)('hello');

    ($this->save)(['path' => 'tests/ImporterTest.php', 'content' => 'hello', 'base_sha256' => ''])->assertOk()->assertJsonPath('state', 'saved');

    expect(($this->writes)())->toBe(1);
});

it('records no edit when the write fails', function () {
    ($this->onDisk)(PHONE_FILE_OLD);
    ($this->exit)(1);

    ($this->save)()->assertStatus(503)->assertJsonPath('error', 'unavailable');

    expect(ThreadFileEdit::query()->count())->toBe(0);
});

it('refuses a bad save, a read-only folder and a binary file', function () {
    $overLimit = str_repeat('é', intdiv((int) config('yak.files.max_edit_bytes'), 2) + 1);

    foreach ([
        'content' => ['content' => $overLimit],
        'base_sha256' => ['base_sha256' => 'xyz'],
        'path' => ['path' => ''],
    ] as $field => $overrides) {
        ($this->save)($overrides)->assertStatus(422)->assertJsonStructure(['details' => ['errors' => [$field]]]);
    }

    ($this->save)(['scope' => 'sandbox', 'path' => '/usr/bin/x'])->assertStatus(422)->assertJsonPath('details.errors.path.0', 'This folder is read-only.');

    ($this->onDisk)("PNG\0data");
    ($this->save)(['path' => 'public/logo.png'])->assertStatus(422)->assertJsonPath('details.errors.path.0', 'The file cannot be edited as text.');

    expect(($this->writes)())->toBe(0);
});

it('saves nothing once the sandbox is gone or the thread is closed', function () {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => null]);
    ($this->save)()->assertStatus(409)->assertJsonPath('error', 'sandbox_unavailable')->assertJsonPath('details.state', 'destroyed');

    $this->thread->update(['status' => ThreadStatus::Closed, 'closed_at' => now()]);
    ($this->save)()->assertStatus(409)->assertJsonPath('error', 'sandbox_unavailable')->assertJsonPath('details.state', 'closed_destroyed');

    $this->thread->update(['sandbox_state' => ThreadSandboxState::Running]);
    ($this->save)()->assertStatus(409)->assertExactJson(['error' => 'thread_closed', 'message' => 'This thread is closed.']);

    expect($this->sandboxes->calls)->toBe([])->and(ThreadFileEdit::query()->count())->toBe(0);
});
