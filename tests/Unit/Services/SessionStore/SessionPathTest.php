<?php

use App\Services\SessionStore\SegmentCipher;
use App\Services\SessionStore\SessionStore;

const PATH_SESSION = 'a0a0a0a0-0000-4000-8000-000000000001';

it('accepts the session file layout and says how each file is written', function (string $session, string $path, string $mode): void {
    $store = new SessionStore(new SegmentCipher);

    expect($store->isValidPath($session, $path))->toBeTrue()
        ->and($store->modeFor($path))->toBe($mode);
})->with([
    'transcript' => [PATH_SESSION, PATH_SESSION . '.jsonl', 'append'],
    'upper case id' => [strtoupper(PATH_SESSION), strtoupper(PATH_SESSION) . '.jsonl', 'append'],
    'subagent' => [PATH_SESSION, PATH_SESSION . '/subagents/agent-1.jsonl', 'append'],
    'subagent meta' => [PATH_SESSION, PATH_SESSION . '/subagents/agent-1.meta.json', 'whole'],
    'tool result' => [PATH_SESSION, PATH_SESSION . '/tool-results/deep/out.txt', 'immutable'],
    'tool result named like meta' => [PATH_SESSION, PATH_SESSION . '/tool-results/a.meta.json', 'immutable'],
    'memory' => ['_memory', 'memory/MEMORY.md', 'whole'],
]);

it('refuses every other id and path', function (string $session, string $path): void {
    expect((new SessionStore(new SegmentCipher))->isValidPath($session, $path))->toBeFalse();
})->with([
    'traversing id' => ['../x', '../x.jsonl'],
    'id that is no uuid' => ['not-a-uuid', 'not-a-uuid.jsonl'],
    'absolute path' => [PATH_SESSION, '/etc/passwd'],
    'another session' => [PATH_SESSION, 'b0b0b0b0-0000-4000-8000-000000000002.jsonl'],
    'prefix before the transcript' => [PATH_SESSION, 'x/' . PATH_SESSION . '.jsonl'],
    'suffix after the transcript' => [PATH_SESSION, PATH_SESSION . '.jsonl.bak'],
    'traversing tool result' => [PATH_SESSION, PATH_SESSION . '/tool-results/../x.jsonl'],
    'two dots inside a name' => [PATH_SESSION, PATH_SESSION . '/tool-results/a..b'],
    'hidden tool result' => [PATH_SESSION, PATH_SESSION . '/tool-results/.env'],
    'other subagent file' => [PATH_SESSION, PATH_SESSION . '/subagents/notes.bin'],
    'other folder' => [PATH_SESSION, PATH_SESSION . '/notes.bin'],
    'nested memory' => ['_memory', 'memory/a/b.md'],
    'traversing memory' => ['_memory', 'memory/../x'],
    'two dots in memory' => ['_memory', 'memory/a..b'],
    'memory parent' => ['_memory', 'memory/..'],
    'absolute memory' => ['_memory', '/memory/x.md'],
    'outside memory' => ['_memory', 'other/x.md'],
    'hidden memory' => ['_memory', 'memory/.hidden'],
    'memory under a session id' => [PATH_SESSION, 'memory/MEMORY.md'],
]);
