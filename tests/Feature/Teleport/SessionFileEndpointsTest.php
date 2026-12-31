<?php

use App\Enums\TeleportDirection;
use App\Enums\TeleportState;
use App\Http\Controllers\Api\Cli\SessionFileController;
use App\Models\Teleport;
use App\Models\Thread;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

const TELEPORT_SESSION_ID = 'b1b1b1b1-0000-4000-8000-000000000002';

beforeEach(function () {
    $this->storePath = sys_get_temp_dir() . '/' . Str::uuid();
    config()->set('yak.threads.session_store_path', $this->storePath);
    config()->set('yak.threads.session_store_key', base64_encode(sodium_crypto_secretbox_keygen()));
    [$this->device, $this->token] = makeDevice();
    $this->thread = Thread::factory()->create(['owner_side' => 'device', 'owner_device_id' => $this->device->id]);
    $this->teleport = Teleport::factory()->up()->create(['thread_id' => $this->thread->id, 'device_id' => $this->device->id]);
    $this->base = "/api/cli/v1/threads/{$this->thread->public_id}/session";
    $this->rel = TELEPORT_SESSION_ID . '.jsonl';
});

afterEach(function () {
    File::deleteDirectory($this->storePath);
});

function teleportAppend(string $rel, int $offset, string $chunk, string $tail = ''): array
{
    return [
        'session_id' => TELEPORT_SESSION_ID,
        'rel_path' => $rel,
        'offset' => $offset,
        'chunk' => base64_encode($chunk),
        'chunk_sha256' => hash('sha256', $chunk),
        'tail_sha256' => hash('sha256', $tail),
    ];
}

/**
 * Sends bytes as a raw body with the other fields in the query string, the way the CLI uploads.
 *
 * @param  array<string, mixed>  $query
 */
function teleportRaw(string $method, string $uri, array $query, string $bytes, string $token): TestResponse
{
    $headers = cliHeaders($token) + ['Content-Type' => 'application/octet-stream'];
    $server = collect($headers)->mapWithKeys(fn (string $value, string $name): array => [
        $name === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_' . strtoupper(str_replace('-', '_', $name)) => $value,
    ])->all();

    return test()->call($method, $uri . '?' . http_build_query($query), [], [], [], $server, $bytes);
}

function teleportQuery(string $rel): string
{
    return '?session_id=' . TELEPORT_SESSION_ID . '&rel_path=' . $rel;
}

it('appends in order and answers a gap or a changed tail with 409', function () {
    $append = fn (int $offset, string $chunk, string $tail = '') => $this->postJson("{$this->base}/append", teleportAppend($this->rel, $offset, $chunk, $tail), cliHeaders($this->token));

    $append(50, "a\n")->assertStatus(409)->assertJsonPath('error', 'session_conflict')->assertJsonPath('reason', 'gap')->assertJsonPath('length', 0);
    $first = $append(0, "a\nunfinished")->assertOk()->assertExactJson(['length' => 2]);
    $append(0, "a\n")->assertOk()->assertExactJson(['length' => 2]);
    $append(2, "b\n", 'not the tail')->assertStatus(409)->assertJsonPath('error', 'session_conflict')->assertJsonPath('reason', 'diverged')->assertJsonPath('length', 2);

    $this->getJson("{$this->base}/length" . teleportQuery($this->rel), cliHeaders($this->token))->assertOk()->assertExactJson(['length' => 2]);
    expect($first->headers->getCookies())->toBe([]);
});

it('checkpoints matched and unmatched', function () {
    $this->postJson("{$this->base}/append", teleportAppend($this->rel, 0, "a\n"), cliHeaders($this->token))->assertOk();
    $payload = ['session_id' => TELEPORT_SESSION_ID, 'rel_path' => $this->rel, 'sha256' => hash('sha256', "a\n")];

    $this->postJson("{$this->base}/checkpoint", $payload, cliHeaders($this->token))
        ->assertOk()->assertExactJson(['matched' => true, 'length' => 2]);

    $this->postJson("{$this->base}/checkpoint", ['sha256' => hash('sha256', 'other')] + $payload, cliHeaders($this->token))
        ->assertStatus(409)
        ->assertJsonPath('error', 'session_conflict')
        ->assertJsonPath('matched', false)
        ->assertJsonPath('length', 2);
});

it('writes an immutable file once and replaces a whole file, also from a raw body', function () {
    $put = fn (string $session, string $rel, string $content) => $this->putJson("{$this->base}/file", ['session_id' => $session, 'rel_path' => $rel, 'content' => base64_encode($content)], cliHeaders($this->token))->assertOk();
    $memory = "{$this->base}/read?session_id=_memory&rel_path=memory/notes.md";
    $immutable = TELEPORT_SESSION_ID . '/tool-results/out.txt';

    $put(TELEPORT_SESSION_ID, $immutable, 'first')->assertExactJson(['stored' => true]);
    $put(TELEPORT_SESSION_ID, $immutable, 'second')->assertExactJson(['stored' => false]);

    $put('_memory', 'memory/notes.md', 'one');
    $put('_memory', 'memory/notes.md', 'two')->assertExactJson(['stored' => true]);
    $this->get($memory, cliHeaders($this->token))->assertOk()->assertStreamedContent('two');

    teleportRaw('PUT', "{$this->base}/file", ['session_id' => '_memory', 'rel_path' => 'memory/notes.md'], "raw \x00 bytes", $this->token)
        ->assertOk()->assertExactJson(['stored' => true]);
    $this->get($memory, cliHeaders($this->token))->assertOk()->assertStreamedContent("raw \x00 bytes");
});

it('reads a window of a file and lists files', function () {
    $read = fn (string $window = '') => $this->get("{$this->base}/read" . teleportQuery($this->rel) . $window, cliHeaders($this->token));
    $read()->assertNotFound();
    $this->postJson("{$this->base}/append", teleportAppend($this->rel, 0, "ab\ncd\nef\n"), cliHeaders($this->token))->assertOk();

    $read('&offset=3')->assertOk()->assertStreamedContent("cd\nef\n")->assertHeader('Content-Type', 'application/octet-stream');
    $read('&limit=4')->assertOk()->assertStreamedContent("ab\nc");
    $read('&offset=4&limit=4')->assertOk()->assertStreamedContent("d\nef");
    $read('&offset=7&limit=100')->assertOk()->assertStreamedContent("f\n");
    $read('&limit=0')->assertStatus(422);

    $this->getJson("{$this->base}/files?session_id=" . TELEPORT_SESSION_ID, cliHeaders($this->token))
        ->assertOk()->assertJsonPath('files.0.rel_path', $this->rel)->assertJsonPath('files.0.length', 9);
    $this->getJson("{$this->base}/tree?session_id=" . TELEPORT_SESSION_ID, cliHeaders($this->token))
        ->assertOk()->assertJsonStructure(['entries']);
});

it('appends a raw chunk with a line longer than 1 MiB', function () {
    $chunk = str_repeat('a', 2 * 1024 * 1024) . "\n";
    $query = ['session_id' => TELEPORT_SESSION_ID, 'rel_path' => $this->rel, 'offset' => 0, 'chunk_sha256' => hash('sha256', $chunk), 'tail_sha256' => hash('sha256', '')];

    teleportRaw('POST', "{$this->base}/append", $query, $chunk, $this->token)
        ->assertOk()->assertExactJson(['length' => strlen($chunk)]);
});

it('answers 413 for a raw chunk over the limit', function () {
    $chunk = str_repeat('a', SessionFileController::CHUNK_LIMIT_BYTES) . "\n";
    $query = ['session_id' => TELEPORT_SESSION_ID, 'rel_path' => $this->rel, 'offset' => 0, 'chunk_sha256' => hash('sha256', $chunk), 'tail_sha256' => hash('sha256', '')];

    teleportRaw('POST', "{$this->base}/append", $query, $chunk, $this->token)
        ->assertStatus(413)->assertJsonPath('error', 'payload_too_large');
});

it('answers 422 for an invalid path', function () {
    $this->getJson("{$this->base}/length?session_id=" . TELEPORT_SESSION_ID . '&rel_path=../etc/passwd', cliHeaders($this->token))
        ->assertStatus(422)->assertJsonPath('error', 'validation_failed');
});

it('allows only reads once the teleport is preparing', function () {
    $this->teleport->update(['state' => TeleportState::Preparing]);
    $body = ['session_id' => TELEPORT_SESSION_ID, 'rel_path' => $this->rel, 'sha256' => hash('sha256', '')];

    foreach ([['POST', 'append'], ['POST', 'checkpoint'], ['PUT', 'file']] as [$method, $endpoint]) {
        $this->json($method, "{$this->base}/{$endpoint}", $body, cliHeaders($this->token))
            ->assertStatus(409)->assertJsonPath('error', 'no_open_teleport');
    }

    foreach (['length', 'files', 'tree'] as $endpoint) {
        $this->getJson("{$this->base}/{$endpoint}" . teleportQuery($this->rel), cliHeaders($this->token))->assertOk();
    }

    $this->getJson("{$this->base}/read" . teleportQuery($this->rel), cliHeaders($this->token))->assertNotFound();
});

it('refuses another device and allows reads of a ready down teleport', function () {
    [, $otherToken] = makeDevice($this->device->user);
    $this->getJson("{$this->base}/length" . teleportQuery($this->rel), cliHeaders($otherToken))
        ->assertStatus(409)->assertJsonPath('error', 'no_open_teleport');

    $this->teleport->update(['direction' => TeleportDirection::Down, 'state' => TeleportState::Ready]);
    $this->getJson("{$this->base}/length" . teleportQuery($this->rel), cliHeaders($this->token))->assertOk();
});

it('limits session calls to 1200 a minute for each device', function () {
    [$otherDevice, $otherToken] = makeDevice($this->device->user);
    $otherThread = Thread::factory()->create();
    Teleport::factory()->up()->create(['thread_id' => $otherThread->id, 'device_id' => $otherDevice->id]);
    $url = "{$this->base}/length" . teleportQuery($this->rel);

    foreach (range(1, 1199) as $call) {
        app(CacheRateLimiter::class)->hit(md5('cli-session' . 'device:' . $this->device->id), 60);
    }

    $this->getJson($url, cliHeaders($this->token))->assertOk();
    $this->getJson($url, cliHeaders($this->token))
        ->assertStatus(429)->assertJsonPath('error', 'rate_limited')->assertHeader('Retry-After');
    $this->getJson("/api/cli/v1/threads/{$otherThread->public_id}/session/length" . teleportQuery($this->rel), cliHeaders($otherToken))->assertOk();
});

it('keeps session calls out of the 120 a minute device limit', function () {
    foreach (range(1, 120) as $call) {
        app(CacheRateLimiter::class)->hit(md5('cli-device' . 'device:' . $this->device->id), 60);
    }

    $this->getJson('/api/cli/v1/me', cliHeaders($this->token))->assertStatus(429);
    $this->getJson("{$this->base}/length" . teleportQuery($this->rel), cliHeaders($this->token))->assertOk();
});
