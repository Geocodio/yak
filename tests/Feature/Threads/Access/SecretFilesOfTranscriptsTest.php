<?php

use App\Models\Thread;
use App\Models\ThreadSession;
use App\Services\SessionStore\SessionStore;
use App\Services\Threads\ThreadSecretFiles;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->storePath = sys_get_temp_dir() . '/' . Str::uuid();
    config()->set('yak.threads.session_store_path', $this->storePath);
    config()->set('yak.threads.session_store_key', base64_encode(sodium_crypto_secretbox_keygen()));
    $this->thread = Thread::factory()->create();
});

afterEach(function () {
    File::deleteDirectory($this->storePath);
});

/**
 * Appends lines as the main transcript of a new session.
 *
 * @param  list<string>  $lines
 */
function secretFilesTranscript(Thread $thread, array $lines): void
{
    $sessionId = (string) Str::uuid();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => $sessionId]);
    $chunk = implode("\n", $lines) . "\n";
    app(SessionStore::class)->append($thread, $sessionId, $sessionId . '.jsonl', 0, $chunk, hash('sha256', $chunk), hash('sha256', ''));
}

function secretFilesToolUse(string $tool, array $input): string
{
    return json_encode(['message' => ['content' => [['type' => 'tool_use', 'name' => $tool, 'input' => $input]]]]);
}

test('lists each secret-looking file that a file tool used once, with its path normalised, and never any content', function () {
    secretFilesTranscript($this->thread, [
        'not json at all',
        '"just a string"',
        json_encode(['message' => ['content' => [['type' => 'tool_use', 'name' => 'Read']]]]),
        json_encode(['message' => ['content' => 'plain string']]),
        json_encode(['message' => ['content' => [['type' => 'tool_result', 'content' => 'API_KEY=hunter2']]]]),
        secretFilesToolUse('Read', ['file_path' => '/repo/.env']),
        secretFilesToolUse('Edit', ['file_path' => '/repo/.env']),
        secretFilesToolUse('Edit', ['file_path' => 'config\\.npmrc']),
        json_encode(['message' => ['content' => [['type' => 'text', 'text' => 'Reading it'], ['type' => 'tool_use', 'name' => 'Read', 'input' => ['file_path' => '/repo/deploy.pem']]]]]),
        secretFilesToolUse('Write', ['file_path' => '/repo/keys/a.pem']),
        secretFilesToolUse('NotebookEdit', ['notebook_path' => '/repo/secrets.json']),
        secretFilesToolUse('Read', ['file_path' => '/repo/app/User.php']),
        secretFilesToolUse('Bash', ['file_path' => '/repo/other.pem']),
    ]);
    secretFilesTranscript($this->thread, [
        secretFilesToolUse('Read', ['file_path' => '/repo/src/../.ENV']),
        secretFilesToolUse('Read', ['file_path' => '/repo//config/./id_rsa/']),
    ]);

    $result = app(ThreadSecretFiles::class)->for($this->thread);

    expect($result)->toBe(['files' => ['/repo/.ENV', '/repo/.env', '/repo/config/id_rsa', '/repo/deploy.pem', '/repo/keys/a.pem', '/repo/secrets.json', 'config/.npmrc'], 'memoryFolder' => null, 'memoryFiles' => []]);
});

test('a thread with no sessions has empty lists, and its memory files are listed by name', function () {
    expect(app(ThreadSecretFiles::class)->for($this->thread))->toBe(['files' => [], 'memoryFolder' => null, 'memoryFiles' => []]);

    app(SessionStore::class)->putWhole($this->thread, SessionStore::MEMORY_SESSION_ID, 'memory/MEMORY.md', 'notes');
    app(SessionStore::class)->putWhole($this->thread, SessionStore::MEMORY_SESSION_ID, 'memory/db.md', 'more');
    $result = app(ThreadSecretFiles::class)->for($this->thread);

    expect($result['memoryFolder'])->toBe('memory/')
        ->and($result['memoryFiles'])->toEqualCanonicalizing(['MEMORY.md', 'db.md']);
});
