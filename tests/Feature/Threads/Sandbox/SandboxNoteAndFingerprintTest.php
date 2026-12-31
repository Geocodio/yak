<?php

use App\Enums\ThreadSandboxState;
use App\Models\Dataset;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\SessionStore\SessionStore;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\EnvironmentNote;
use App\Services\Threads\SetupScriptHash;
use App\Services\Threads\TouchedIgnoredFiles;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

function fingerprintThread(array $attributes = []): Thread
{
    return Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/app', ...$attributes]);
}

test('the note is markdown on stdin, without environment values, and no sections remove it', function () {
    $thread = fingerprintThread();

    app(EnvironmentNote::class)->write($thread, ['Paths' => 'Mapped.', 'Ran' => ['composer install', 'npm ci']]);
    app(EnvironmentNote::class)->write($thread, []);

    [$written, $removed] = array_column(app(SandboxManager::class)->calls, 'arguments');
    expect($written['command'])->toBe(['sh', '-c', 'mkdir -p /home/yak/.yak && cat > /home/yak/.yak/environment-note.md'])
        ->and($written['stdin'])->toBe("## Paths\nMapped.\n\n## Ran\n- composer install\n- npm ci\n")
        ->and($written['env'])->toBe([])
        ->and($removed['command'])->toBe(['rm', '-f', '/home/yak/.yak/environment-note.md']);
});

test('the restore sections name what came back and what is lost, and leave out the rest', function () {
    $thread = fingerprintThread(['local_repo_path' => '/Users/ada/app']);

    $sections = app(EnvironmentNote::class)->sectionsForRestore($thread, ['composer install'], true, str_repeat('a', 40), null, ['.env', 'storage/seed.sql']);

    expect($sections['Paths'])->toContain('/Users/ada/app')->toContain('/workspace')
        ->and($sections['Refresh commands that ran'])->toBe(['composer install'])
        ->and($sections['Missing gitignored files'])->toBe(['Gitignored files you used earlier are gone; regenerate them in .yak/setup.sh:', '.env', 'storage/seed.sql'])
        ->and($sections['Restore'])->toBe(['Ran .yak/setup.sh', 'Restored uncommitted work from the last WIP commit', 'Sandbox-only state (database rows, installs not in .yak/setup.sh) was lost'])
        ->and(array_key_last($sections))->toBe('Restore');

    $bare = app(EnvironmentNote::class)->sectionsForRestore(fingerprintThread(), [], false, null);

    expect($bare)->toBe(['Restore' => ['Sandbox-only state (database rows, installs not in .yak/setup.sh) was lost']]);
});

test('a thread with several repositories lists them, what gets lost and which setups failed', function () {
    $thread = fingerprintThread();
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);

    expect(app(EnvironmentNote::class)->sectionsForRepositories($thread))->toBe([]);

    ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/lib', 'sandbox_path' => '/home/yak/extras/lib']);
    ThreadRepository::factory()->context()->failed('setup.sh exited with 2')->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'sandbox_path' => '/home/yak/extras/docs']);
    Dataset::factory()->create(['repository_id' => Repository::factory()->create(['slug' => 'acme/lib'])->id]);

    $sections = app(EnvironmentNote::class)->sectionsForRepositories($thread);

    expect($sections['Repositories'])->toBe(['/workspace: acme/app (primary)', '/home/yak/extras/lib: acme/lib (changes)', '/home/yak/extras/docs: acme/docs (context)'])
        ->and($sections['Context edits'])->toContain('lost')
        ->and($sections['Datasets'])->toBe(['acme/lib: dataset not attached'])
        ->and($sections['Failed setups'])->toBe(['acme/docs: setup.sh exited with 2']);
});

test('the gitignored files a conversation touched with a file tool are found', function () {
    $store = sys_get_temp_dir() . '/' . Str::uuid();
    config()->set('yak.threads.session_store_path', $store);
    config()->set('yak.threads.session_store_key', base64_encode(sodium_crypto_secretbox_keygen()));
    $thread = fingerprintThread(['local_repo_path' => '/Users/ada/widgets']);
    $session = 'a1a1a1a1-0000-4000-8000-000000000008';

    expect(app(TouchedIgnoredFiles::class)->missing($thread, $session))->toBe([])
        ->and(app(SandboxManager::class)->calls)->toBe([]);

    $use = fn (string $name, array $input): string => json_encode(['message' => ['content' => [['type' => 'tool_use', 'name' => $name, 'input' => $input]]]]);
    $chunk = implode("\n", [
        $use('Read', ['file_path' => '/Users/ada/widgets/.env']),
        $use('Edit', ['file_path' => '/workspace/app.php']),
        $use('Grep', ['path' => '/workspace/storage']),
        $use('Bash', ['file_path' => '/workspace/secret']),
        $use('Read', ['file_path' => '/etc/hosts']),
    ]) . "\n";
    app(SessionStore::class)->append($thread, $session, "{$session}.jsonl", 0, $chunk, hash('sha256', $chunk), hash('sha256', ''));
    app(SandboxManager::class)->queueExecResult(Process::result(".env\nstorage\n"));

    expect(app(TouchedIgnoredFiles::class)->missing($thread, $session))->toBe(['.env', 'storage'])
        ->and(app(SandboxManager::class)->calls[0]['arguments']['command'])->toBe(['git', '-C', '/workspace', 'check-ignore', '--', '.env', 'app.php', 'storage']);

    File::deleteDirectory($store);
});

test('the setup script fingerprint is read from a thread sandbox, and is null without the file', function () {
    $thread = fingerprintThread();
    app(SandboxManager::class)->queueExecResult(Process::result('echo hi'));
    app(SandboxManager::class)->queueExecResult(Process::result('partial', 'No such file', 1));

    expect(app(SetupScriptHash::class)->forSandbox($thread))->toBe(hash('sha256', Process::result('echo hi')->output()))
        ->and(app(SetupScriptHash::class)->forSandbox($thread))->toBeNull();
});

test('the setup script fingerprint is read from a container by name', function () {
    Process::fake(['*incus*' => Process::result('echo hi')]);

    expect(app(SetupScriptHash::class)->forSandbox('yak-setup-1'))->toBe(hash('sha256', Process::result('echo hi')->output()));
    Process::assertRan(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), '/workspace/.yak/setup.sh'));
});
