<?php

use App\Models\Thread;
use App\Services\SessionStore\SessionStore;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->storePath = sys_get_temp_dir() . '/' . Str::uuid();
    config()->set('yak.threads.session_store_path', $this->storePath);
    config()->set('yak.threads.session_store_key', base64_encode(sodium_crypto_secretbox_keygen()));
    $this->thread = Thread::factory()->create();
    $this->base = "/internal/session-store/{$this->thread->id}";
    $this->sid = 'a0a0a0a0-0000-4000-8000-000000000001';
    $this->rel = $this->sid . '.jsonl';
});

afterEach(function () {
    File::deleteDirectory($this->storePath);
});

it('reads back the files of its own thread byte for byte', function () {
    $first = json_encode(['uuid' => 'u1', 'text' => 'blåbærgrød 日本語'], JSON_UNESCAPED_UNICODE) . "\n";
    $second = json_encode(['uuid' => 'u2', 'parentUuid' => 'u1']) . "\n";
    $all = $first . $second;
    $store = app(SessionStore::class);
    $store->append($this->thread, $this->sid, $this->rel, 0, $all, hash('sha256', $all), hash('sha256', ''));
    $store->putWhole($this->thread, $this->sid, "{$this->sid}/subagents/x.meta.json", '{}');
    $store->append(Thread::factory()->create(), $this->sid, $this->rel, 0, "theirs\n", hash('sha256', "theirs\n"), hash('sha256', ''));
    $this->withToken($this->thread->sessionStoreToken());
    $read = fn (string $query = '') => $this->get("{$this->base}/read?session_id={$this->sid}&rel_path={$this->rel}{$query}")->assertOk();

    $read()->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Content-Length', (string) strlen($all));
    expect($read()->streamedContent())->toBe($all);

    // One byte past the start of å is inside a multi-byte character.
    $middle = strpos($all, 'å') + 1;
    $split = $read("&offset={$middle}")->assertHeader('Content-Length', (string) (strlen($all) - $middle));
    expect($split->streamedContent())->toBe(substr($all, $middle));

    $past = $read('&offset=100000')->assertHeader('Content-Length', '0');
    expect($past->streamedContent())->toBe('');

    $this->get("{$this->base}/read?session_id={$this->sid}&rel_path={$this->sid}/subagents/none.jsonl")->assertNotFound();

    $this->getJson("{$this->base}/files?session_id={$this->sid}")->assertOk()->assertExactJson(['files' => [
        ['rel_path' => $this->rel, 'mode' => 'append', 'length' => strlen($all), 'sha256' => null],
        ['rel_path' => "{$this->sid}/subagents/x.meta.json", 'mode' => 'whole', 'length' => 2, 'sha256' => hash('sha256', '{}')],
    ]]);

    $this->getJson("{$this->base}/tree?session_id={$this->sid}")->assertOk()->assertExactJson(['entries' => [
        ['uuid' => 'u1', 'parent_uuid' => null, 'rel_path' => $this->rel, 'offset' => 0],
        ['uuid' => 'u2', 'parent_uuid' => 'u1', 'rel_path' => $this->rel, 'offset' => strlen($first)],
    ]]);
});

it('streams a large stored file in ranges without holding it in memory', function () {
    $content = random_bytes(8 * 1048576);
    $path = "{$this->sid}/tool-results/big.txt";
    $store = app(SessionStore::class);
    $store->putImmutable($this->thread, $this->sid, $path, str_split($content, 1048576));
    $expected = substr($content, 1048570, 12);
    unset($content);

    memory_reset_peak_usage();
    $before = memory_get_peak_usage();
    $length = 0;
    foreach ($store->readChunks($this->thread, $this->sid, $path, 1000) as $chunk) {
        $length += strlen($chunk);
    }

    expect(memory_get_peak_usage() - $before)->toBeLessThan(5 * 1048576)
        ->and($length)->toBe(8 * 1048576 - 1000)
        ->and(implode('', iterator_to_array($store->readChunks($this->thread, $this->sid, $path, 1048570, 12), false)))->toBe($expected);

    $this->withToken($this->thread->sessionStoreToken())
        ->get("{$this->base}/read?session_id={$this->sid}&rel_path={$path}&offset=8388588")
        ->assertOk()
        ->assertHeader('Content-Length', '20');
});
