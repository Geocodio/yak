<?php

use App\Models\SessionEntry;
use App\Models\SessionFile;
use App\Models\SessionFileSegment;
use App\Models\Thread;
use App\Services\SessionStore\SessionStore;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->storePath = sys_get_temp_dir() . '/' . Str::uuid();
    config(['yak.threads.session_store_path' => $this->storePath, 'yak.threads.session_store_key' => base64_encode(sodium_crypto_secretbox_keygen())]);
    $this->thread = Thread::factory()->create();
    $this->store = app(SessionStore::class);
    $this->sid = 'a0a0a0a0-0000-4000-8000-000000000001';
    $this->rel = $this->sid . '.jsonl';
    // Appends the way the client does: with the hash of the up to 256 bytes before the offset.
    $this->append = function (string $existing, string $chunk, ?int $offset = null, ?string $rel = null, ?Thread $thread = null) {
        $offset ??= strlen($existing);
        $tail = substr($existing, max(0, $offset - 256), min(256, $offset));

        return $this->store->append($thread ?? $this->thread, $this->sid, $rel ?? $this->rel, $offset, $chunk, hash('sha256', $chunk), hash('sha256', $tail));
    };
    $this->stored = fn (?string $rel = null, ?Thread $thread = null): string => $this->store->read($thread ?? $this->thread, $this->sid, $rel ?? $this->rel);
});

afterEach(function (): void {
    File::deleteDirectory($this->storePath);
});

it('keeps whole lines only, as encrypted segments that only the owner of the process can read', function (): void {
    $half = ($this->append)('', 'plaintext');
    expect([$half->status, $half->length, $half->duplicate])->toBe([200, 0, false])
        ->and(SessionFileSegment::query()->count())->toBe(0);

    expect(($this->append)('', "plaintext secret\nhalf")->length)->toBe(17)
        ->and(($this->append)("plaintext secret\n", "two\n")->length)->toBe(21)
        ->and(($this->stored)())->toBe("plaintext secret\ntwo\n")
        ->and(($this->stored)($this->sid . '/subagents/none.jsonl'))->toBe('');

    $directory = "{$this->storePath}/{$this->thread->id}/" . SessionFile::query()->sole()->id;
    expect(array_map(basename(...), File::files($directory)))->toBe(['0.seg', '17.seg'])
        ->and(fileperms("{$directory}/0.seg") & 0777)->toBe(0600)
        ->and(fileperms($directory) & 0777)->toBe(0700)
        ->and(File::get("{$directory}/0.seg"))->not->toContain('plaintext');
});

it('takes a retry as a duplicate and refuses a gap or different bytes', function (): void {
    $gap = ($this->append)('', "x\n", 10);
    expect([$gap->status, $gap->reason, $gap->length])->toBe([409, 'gap', 0]);

    ($this->append)('', "one\n");

    $retry = ($this->append)('', "one\n");
    expect([$retry->status, $retry->duplicate, $retry->length])->toBe([200, true, 4]);

    $other = ($this->append)('', "two\n");
    expect([$other->status, $other->reason, $other->length])->toBe([409, 'diverged', 4]);

    $wrongTail = ($this->append)("six\n", "two\n");
    expect([$wrongTail->status, $wrongTail->reason, $wrongTail->length])->toBe([409, 'diverged', 4]);

    $longer = ($this->append)('', "one\ntwo\n");
    expect([$longer->status, $longer->duplicate, $longer->length])->toBe([200, true, 8])
        ->and(($this->stored)())->toBe("one\ntwo\n");
});

it('compares only the last 256 bytes before the offset, across segments', function (): void {
    $first = str_repeat('a', 300) . "\n";
    ($this->append)('', $first);
    ($this->append)($first, "two\n");

    expect(($this->append)($first . "two\n", "three\n")->length)->toBe(strlen($first) + 10);
});

it('refuses a wrong hash, a bad path or the wrong kind of write and leaves nothing behind', function (Closure $write): void {
    expect(fn () => $write($this->store, $this->thread, $this->sid))->toThrow(InvalidArgumentException::class)
        ->and(SessionFile::query()->count())->toBe(0)
        ->and(is_dir($this->storePath))->toBeFalse();
})->with([
    'chunk hash' => [fn (SessionStore $store, Thread $thread, string $sid) => $store->append($thread, $sid, "{$sid}.jsonl", 0, "x\n", str_repeat('0', 64), hash('sha256', ''))],
    'append to another session' => [fn (SessionStore $store, Thread $thread, string $sid) => $store->append($thread, $sid, 'b0b0b0b0-0000-4000-8000-000000000002.jsonl', 0, "x\n", hash('sha256', "x\n"), hash('sha256', ''))],
    'append to a whole file' => [fn (SessionStore $store, Thread $thread, string $sid) => $store->append($thread, $sid, "{$sid}/subagents/a.meta.json", 0, "x\n", hash('sha256', "x\n"), hash('sha256', ''))],
    'traversing whole write' => [fn (SessionStore $store, Thread $thread) => $store->putWhole($thread, '_memory', 'memory/../x', 'x')],
    'overwrite of a transcript' => [fn (SessionStore $store, Thread $thread, string $sid) => $store->putWhole($thread, $sid, "{$sid}.jsonl", 'x')],
    'traversing immutable write' => [fn (SessionStore $store, Thread $thread, string $sid) => $store->putImmutable($thread, $sid, "{$sid}/tool-results/../x", 'x')],
    'immutable write of a transcript' => [fn (SessionStore $store, Thread $thread, string $sid) => $store->putImmutable($thread, $sid, "{$sid}.jsonl", 'x')],
]);

it('stamps the checkpoint on a match and only warns on a mismatch', function (): void {
    ($this->append)('', "aaa\nbbb\n");
    Log::spy();

    expect($this->store->checkpoint($this->thread, $this->sid, $this->rel, hash('sha256', "aaa\nbXb\n")))->toBeFalse()
        ->and($this->store->checkpoint($this->thread, $this->sid, $this->sid . '/subagents/none.jsonl', hash('sha256', '')))->toBeFalse()
        ->and(($this->stored)())->toBe("aaa\nbbb\n")
        ->and(SessionFile::query()->sole()->checkpoint_sha256)->toBeNull();
    Log::shouldHaveReceived('warning')->twice();

    expect($this->store->checkpoint($this->thread, $this->sid, $this->rel, hash('sha256', "aaa\nbbb\n")))->toBeTrue()
        ->and(SessionFile::query()->sole()->only(['sha256', 'checkpoint_sha256']))->toBe([
            'sha256' => hash('sha256', "aaa\nbbb\n"),
            'checkpoint_sha256' => hash('sha256', "aaa\nbbb\n"),
        ]);
});

it('replaces a whole file with its old segments and keeps the first immutable one', function (): void {
    $meta = $this->sid . '/subagents/agent-1.meta.json';
    $this->store->putWhole($this->thread, $this->sid, $meta, ['ve', 'rsion one']);
    $this->store->putWhole($this->thread, $this->sid, $meta, 'v2');

    expect(($this->stored)($meta))->toBe('v2')
        ->and(SessionFileSegment::query()->count())->toBe(1)
        ->and(File::allFiles($this->storePath))->toHaveCount(1)
        ->and(SessionFile::query()->sole()->only(['mode', 'length', 'sha256']))->toBe(['mode' => 'whole', 'length' => 2, 'sha256' => hash('sha256', 'v2')]);

    $result = $this->sid . '/tool-results/out.txt';
    expect($this->store->putImmutable($this->thread, $this->sid, $result, 'first'))->toBeTrue()
        ->and($this->store->putImmutable($this->thread, $this->sid, $result, 'second'))->toBeFalse()
        ->and(($this->stored)($result))->toBe('first');
});

it('fails loudly when a segment is missing or tampered with', function (Closure $damage): void {
    ($this->append)('', "one\n");
    ($this->append)("one\n", "two\n");
    $damage(SessionFileSegment::query()->firstOrFail()->path);

    expect(fn () => ($this->stored)())->toThrow(RuntimeException::class);
})->with([
    'missing' => [fn (string $path) => unlink($path)],
    'tampered' => [fn (string $path) => File::put($path, substr(File::get($path), 0, -3))],
]);

it('keeps each thread to its own files, entries and deletion', function (): void {
    $other = Thread::factory()->create();
    $fork = $this->sid . '/subagents/fork.jsonl';
    $meta = $this->sid . '/subagents/a.meta.json';
    $first = "{\"uuid\":\"u1\"}\n{\"uuid\":\"u2\",\"parentUuid\":\"u1\"}\nnot json\n";
    ($this->append)('', $first);
    ($this->append)($first, "{\"uuid\":\"u3\",\"parentUuid\":\"u2\"}\n");
    // A fork repeats the uuids of the transcript it was taken from.
    ($this->append)('', "{\"uuid\":\"u1\"}\n", rel: $fork);
    $this->store->putWhole($this->thread, $this->sid, $meta, '{}');
    ($this->append)('', "{\"uuid\":\"u1\"}\n", thread: $other);

    $main = SessionFile::query()->where(['thread_id' => $this->thread->id, 'rel_path' => $this->rel])->sole();

    expect($this->store->tree($this->thread, $this->sid))->toBe([
        ['uuid' => 'u1', 'parent_uuid' => null, 'rel_path' => $this->rel, 'offset' => 0],
        ['uuid' => 'u2', 'parent_uuid' => 'u1', 'rel_path' => $this->rel, 'offset' => 14],
        ['uuid' => 'u3', 'parent_uuid' => 'u2', 'rel_path' => $this->rel, 'offset' => strlen($first)],
        ['uuid' => 'u1', 'parent_uuid' => null, 'rel_path' => $fork, 'offset' => 0],
    ])->and($this->store->tree($other, $this->sid))->toHaveCount(1)
        ->and($this->store->files($this->thread, $this->sid))->toBe([
            ['rel_path' => $this->rel, 'mode' => 'append', 'length' => $main->length, 'sha256' => null],
            ['rel_path' => $meta, 'mode' => 'whole', 'length' => 2, 'sha256' => hash('sha256', '{}')],
            ['rel_path' => $fork, 'mode' => 'append', 'length' => 14, 'sha256' => null],
        ])
        ->and($this->store->length($other, $this->sid, $this->rel))->toBe(14)
        ->and(fn () => SessionEntry::query()->create(['session_id' => $this->sid, 'uuid' => 'u1', 'session_file_id' => $main->id, 'offset' => 0]))->toThrow(UniqueConstraintViolationException::class);

    $this->store->deleteThread($this->thread);

    expect(SessionFile::query()->pluck('thread_id')->all())->toBe([$other->id])
        ->and(SessionFileSegment::query()->count())->toBe(1)
        ->and(SessionEntry::query()->count())->toBe(1)
        ->and(is_dir("{$this->storePath}/{$this->thread->id}"))->toBeFalse()
        ->and(($this->stored)(thread: $other))->toBe("{\"uuid\":\"u1\"}\n");

    $other->delete();

    expect(SessionFile::query()->count() + SessionFileSegment::query()->count() + SessionEntry::query()->count())->toBe(0);
});
