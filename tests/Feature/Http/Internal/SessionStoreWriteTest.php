<?php

use App\Models\Thread;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

const HTTP_SESSION_ID = 'a0a0a0a0-0000-4000-8000-000000000001';

beforeEach(function () {
    $this->storePath = sys_get_temp_dir() . '/' . Str::uuid();
    config()->set('yak.threads.session_store_path', $this->storePath);
    config()->set('yak.threads.session_store_key', base64_encode(sodium_crypto_secretbox_keygen()));
    $thread = Thread::factory()->create();
    $this->base = "/internal/session-store/{$thread->id}";
    $this->rel = HTTP_SESSION_ID . '.jsonl';
    $this->withToken($thread->sessionStoreToken());
});

afterEach(function () {
    File::deleteDirectory($this->storePath);
});

function sessionAppendPayload(string $rel, int $offset, string $chunk, string $tail = ''): array
{
    return [
        'session_id' => HTTP_SESSION_ID,
        'rel_path' => $rel,
        'offset' => $offset,
        'chunk' => base64_encode($chunk),
        'chunk_sha256' => hash('sha256', $chunk),
        'tail_sha256' => hash('sha256', $tail),
    ];
}

it('appends, answers retries and conflicts, and checks a checkpoint', function () {
    $append = fn (int $offset, string $chunk, string $tail = '') => $this->postJson("{$this->base}/append", sessionAppendPayload($this->rel, $offset, $chunk, $tail));
    $checkpoint = fn (string $content) => $this->postJson("{$this->base}/checkpoint", ['session_id' => HTTP_SESSION_ID, 'rel_path' => $this->rel, 'sha256' => hash('sha256', $content)]);

    $append(50, "a\n")->assertStatus(409)->assertExactJson(['reason' => 'gap', 'length' => 0]);
    $append(0, "a\n")->assertOk()->assertExactJson(['length' => 2]);
    $append(0, "a\n")->assertOk()->assertExactJson(['length' => 2]);
    $append(2, "b\n", 'not the tail')->assertStatus(409)->assertExactJson(['reason' => 'diverged', 'length' => 2]);
    $this->getJson("{$this->base}/length?session_id=" . HTTP_SESSION_ID . "&rel_path={$this->rel}")->assertOk()->assertExactJson(['length' => 2]);

    $checkpoint("a\n")->assertOk()->assertExactJson(['matched' => true, 'length' => 2]);
    $checkpoint('nope')->assertStatus(409)->assertExactJson(['matched' => false, 'length' => 2]);
});

it('refuses bad input and writes nothing', function () {
    $valid = sessionAppendPayload($this->rel, 0, "a\n");

    foreach ([
        ['chunk_sha256' => hash('sha256', 'other')],
        ['chunk' => '***not base64***'],
        ['rel_path' => HTTP_SESSION_ID . '/../x.jsonl'],
        ['rel_path' => HTTP_SESSION_ID . '/subagents/x.meta.json'],
        ['session_id' => '../etc'],
        ['offset' => -1],
    ] as $change) {
        $this->postJson("{$this->base}/append", [...$valid, ...$change])->assertStatus(422);
    }

    $bad = 'session_id=' . HTTP_SESSION_ID . '&rel_path=/etc/passwd';
    $this->getJson("{$this->base}/length?{$bad}")->assertStatus(422);
    $this->getJson("{$this->base}/read?{$bad}")->assertStatus(422);
    $this->postJson("{$this->base}/checkpoint", ['session_id' => HTTP_SESSION_ID, 'rel_path' => '/etc/passwd', 'sha256' => str_repeat('0', 64)])->assertStatus(422);

    foreach ([[$this->rel, base64_encode("a\n")], ['../x', base64_encode('x')], [HTTP_SESSION_ID . '/tool-results/y.txt', '***']] as [$rel, $content]) {
        $this->putJson("{$this->base}/file", ['session_id' => HTTP_SESSION_ID, 'rel_path' => $rel, 'content' => $content])->assertStatus(422);
    }

    expect(File::exists($this->storePath))->toBeFalse();
});

it('overwrites whole and memory files and keeps the first immutable one', function () {
    $put = fn (string $sessionId, string $rel, string $content) => $this->putJson("{$this->base}/file", ['session_id' => $sessionId, 'rel_path' => $rel, 'content' => base64_encode($content)])->assertOk();
    $read = fn (string $sessionId, string $rel) => $this->get("{$this->base}/read?session_id={$sessionId}&rel_path={$rel}")->assertOk()->streamedContent();

    $immutable = HTTP_SESSION_ID . '/tool-results/y.txt';
    $put(HTTP_SESSION_ID, $immutable, 'first')->assertExactJson(['stored' => true]);
    $put(HTTP_SESSION_ID, $immutable, 'second')->assertExactJson(['stored' => false]);
    expect($read(HTTP_SESSION_ID, $immutable))->toBe('first');

    foreach ([[HTTP_SESSION_ID, HTTP_SESSION_ID . '/subagents/agent-1.meta.json'], ['_memory', 'memory/notes.md']] as [$sessionId, $rel]) {
        $put($sessionId, $rel, 'old')->assertExactJson(['stored' => true]);
        $put($sessionId, $rel, 'new')->assertExactJson(['stored' => true]);
        expect($read($sessionId, $rel))->toBe('new');
    }
});
