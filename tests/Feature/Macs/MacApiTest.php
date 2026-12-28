<?php

use App\Enums\MacRunState;
use App\Models\BuildMac;
use App\Models\MacRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Macs\MacRunFiles;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/../../Support/AppApiHelpers.php';

const MEGABYTE = 1024 ** 2;
const LOG_CUT = "\n[The middle of this log was cut.]\n";

beforeEach(function (): void {
    $this->freezeSecond();
    Storage::fake('artifacts');
    Http::preventStrayRequests();
    Repository::factory()->create(['slug' => 'acme/widgets', 'mac_builds_enabled' => true]);
    $this->token = BuildMac::generateToken();
    $this->mac = BuildMac::factory()->create(['token_hash' => BuildMac::hashToken($this->token)]);
});

function apiRun(?BuildMac $mac = null, MacRunState $state = MacRunState::Running, array $attributes = []): MacRun
{
    return MacRun::factory()->on($mac ?? test()->mac, $state)->create($attributes);
}

/** @param  string|resource|null  $body */
function asMac(string $method, string $path, mixed $body = null, array $server = [], ?string $token = null): TestResponse
{
    return test()->call($method, "/api/mac/v1/{$path}", [], [], [], $server + [
        'HTTP_AUTHORIZATION' => 'Bearer ' . ($token ?? test()->token),
        'CONTENT_TYPE' => 'application/octet-stream',
    ], $body);
}

function asMacJson(string $path, array $data): TestResponse
{
    return test()->postJson("/api/mac/v1/{$path}", $data, ['Authorization' => 'Bearer ' . test()->token]);
}

function sendPart(MacRun $run, string $kind, int $offset, mixed $body): TestResponse
{
    return asMac('POST', "runs/{$run->id}/{$kind}?offset={$offset}", $body);
}

/** @return resource a body of zero bytes that takes no memory */
function zeroBytes(int $bytes): mixed
{
    $file = tmpfile();
    ftruncate($file, $bytes);

    return $file;
}

function storedFile(MacRun $run, string $name): string
{
    return (string) file_get_contents(app(MacRunFiles::class)->folder($run) . '/' . $name);
}

function apiReport(array $changes = []): array
{
    return $changes + [
        'version' => '1.0.0',
        'macos' => '26.1',
        'xcode' => null,
        'slots' => 2,
        'memory_bytes' => 32 * 1024 ** 3,
        'free_disk_bytes' => 200 * 1024 ** 3,
        'problem' => null,
        'vms' => [],
        'runs' => [],
    ];
}

it('answers 401 as JSON without a token of a Mac', function (Closure $authorization): void {
    $this->postJson('/api/mac/v1/report', apiReport(), $authorization())
        ->assertUnauthorized()
        ->assertJsonStructure(['error', 'message'])
        ->assertHeaderMissing('X-Yak-Protocol');
})->with([
    'no token' => [fn (): array => []],
    'a wrong token' => [fn (): array => ['Authorization' => 'Bearer ' . BuildMac::generateToken()]],
    'a device token' => [fn (): array => macWithHeaders()[1]],
    'the token of a removed Mac' => [function (): array {
        test()->mac->delete();

        return ['Authorization' => 'Bearer ' . test()->token];
    }],
]);

it('says what to do without a token', function (): void {
    $this->postJson('/api/mac/v1/report', apiReport())->assertExactJson(['error' => 'unauthenticated', 'message' => 'Add this Mac to Yak again.']);
});

it('answers 401 before it says whether a run exists', function (): void {
    $this->getJson('/api/mac/v1/runs/999999/files')->assertUnauthorized();
});

it('slows down an address that guesses tokens', function (): void {
    foreach (range(1, 60) as $attempt) {
        asMac('POST', 'report', token: 'yakmac_wrong')->assertUnauthorized();
    }

    asMac('POST', 'report', token: 'yakmac_wrong')->assertTooManyRequests()->assertJsonPath('error', 'rate_limited');
    asMacJson('report', apiReport())->assertOk();
});

it('stores a report and answers with the run to start', function (): void {
    $thread = Thread::factory()->create();
    $run = MacRun::factory()->create([
        'thread_id' => $thread->id, 'family_thread_id' => $thread->id,
        'command' => 'swift test', 'setup' => 'brew bundle', 'paths' => ['out'], 'minutes' => 30,
        'files_bytes' => 5, 'files_sha256' => hash('sha256', 'files'),
    ]);

    asMacJson('report', apiReport())->assertOk()->assertExactJson([
        'run' => [
            'id' => $run->id, 'thread' => $thread->public_id, 'command' => 'swift test', 'setup' => 'brew bundle',
            'minutes' => 30, 'paths' => ['out'], 'files_bytes' => 5, 'files_sha256' => hash('sha256', 'files'),
        ],
        'stop_runs' => [],
        'delete_vms' => [],
    ]);

    expect($this->mac->refresh())->version->toBe('1.0.0')->slots->toBe(2)->xcode->toBeNull()->vms->toBe([]);
});

it('tells a paused Mac to stop runs and delete VMs, and gives it no work', function (): void {
    $this->mac->update(['state' => 'paused']);
    MacRun::factory()->create();

    asMacJson('report', apiReport(['vms' => ['gone'], 'runs' => [['id' => 4321, 'state' => 'running']]]))
        ->assertOk()
        ->assertExactJson(['run' => null, 'stop_runs' => [4321], 'delete_vms' => ['gone']]);
});

it('lets a paused Mac finish its run', function (): void {
    $this->mac->update(['state' => 'paused']);
    $run = apiRun();

    sendPart($run, 'log', 0, 'done')->assertOk();
    asMacJson("runs/{$run->id}/finish", ['state' => 'passed', 'exit_code' => 0])->assertNoContent();
});

it('refuses a report that is not valid', function (array $changes, string $field): void {
    asMacJson('report', apiReport($changes))
        ->assertUnprocessable()
        ->assertJsonPath('error', 'validation_failed')
        ->assertJsonStructure(['details' => ['errors' => [$field]]]);
})->with([
    'no version' => [['version' => null], 'version'],
    'a long macos' => [['macos' => str_repeat('a', 65)], 'macos'],
    'a long xcode' => [['xcode' => str_repeat('a', 65)], 'xcode'],
    'no slots' => [['slots' => 0], 'slots'],
    'three slots' => [['slots' => 3], 'slots'],
    'memory in words' => [['memory_bytes' => 'much'], 'memory_bytes'],
    'negative disk' => [['free_disk_bytes' => -1], 'free_disk_bytes'],
    'a long problem' => [['problem' => str_repeat('a', 501)], 'problem'],
    'no vms' => [['vms' => null], 'vms'],
    'eleven vms' => [['vms' => array_fill(0, 11, 'a')], 'vms'],
    'a vm that is no id' => [['vms' => [['a']]], 'vms.0'],
    'no runs' => [['runs' => null], 'runs'],
    'eleven runs' => [['runs' => array_fill(0, 11, ['id' => 1, 'state' => 'running'])], 'runs'],
    'a run without an id' => [['runs' => [['state' => 'running']]], 'runs.0.id'],
    'a finished run' => [['runs' => [['id' => 1, 'state' => 'passed']]], 'runs.0.state'],
]);

it('sends the archive of a run', function (): void {
    $run = apiRun();
    Storage::disk('artifacts')->put($run->folder() . '/files.tar.gz', '0123456789');

    $response = asMac('GET', "runs/{$run->id}/files")->assertOk()->assertHeader('Content-Type', 'application/gzip');
    ob_start();
    $response->baseResponse->sendContent();

    expect(ob_get_clean())->toBe('0123456789')
        ->and($response->headers->get('Cache-Control'))->toContain('private');
});

it('sends a part of the archive for a range', function (): void {
    $run = apiRun();
    Storage::disk('artifacts')->put($run->folder() . '/files.tar.gz', '0123456789');

    $response = asMac('GET', "runs/{$run->id}/files", server: ['HTTP_RANGE' => 'bytes=5-9'])
        ->assertStatus(206)
        ->assertHeader('Content-Range', 'bytes 5-9/10');
    ob_start();
    $response->baseResponse->sendContent();

    expect(ob_get_clean())->toBe('56789');
});

it('stores a part that is sent twice once', function (string $kind, string $file): void {
    $run = apiRun();

    sendPart($run, $kind, 0, 'hello')->assertOk()->assertExactJson(['bytes' => 5]);
    sendPart($run, $kind, 0, 'hello')->assertOk()->assertExactJson(['bytes' => 5]);

    expect(storedFile($run, $file))->toBe('hello')
        ->and($run->refresh()->{"{$kind}_bytes"})->toBe(5);
})->with([['log', 'log.txt'], ['results', 'results.tar.gz']]);

it('adds only the new end of a part that overlaps', function (string $kind, string $file): void {
    $run = apiRun();

    sendPart($run, $kind, 0, 'hello')->assertOk();
    sendPart($run, $kind, 3, 'lo world')->assertOk()->assertExactJson(['bytes' => 11]);

    expect(storedFile($run, $file))->toBe('hello world');
})->with([['log', 'log.txt'], ['results', 'results.tar.gz']]);

it('answers a gap with the count it has', function (): void {
    $run = apiRun();
    sendPart($run, 'log', 0, 'hello')->assertOk();

    sendPart($run, 'log', 6, 'world')
        ->assertConflict()
        ->assertJsonPath('error', 'wrong_offset')
        ->assertJsonPath('details.bytes', 5);
});

it('refuses a part without a usable offset', function (string $query): void {
    $run = apiRun();

    asMac('POST', "runs/{$run->id}/log{$query}", 'hello')->assertUnprocessable()->assertJsonPath('error', 'validation_failed');
})->with(['', '?offset=', '?offset=-1', '?offset=1.5', '?offset=abc']);

it('keeps the count when a write fails, and then writes at the counted position', function (): void {
    $run = apiRun();
    $path = app(MacRunFiles::class)->folder($run) . '/log.txt';
    File::ensureDirectoryExists($path);

    sendPart($run, 'log', 0, 'hello')->assertServerError();
    expect($run->refresh()->log_bytes)->toBe(0);

    File::deleteDirectory($path);
    File::put($path, 'left over bytes of a part that failed');

    sendPart($run, 'log', 0, 'hello')->assertOk();
    expect(storedFile($run, 'log.txt'))->toBe('hello');
});

it('keeps both ends of a log of 11 MB', function (): void {
    $run = apiRun();
    $sent = '';

    foreach (range('a', 'k') as $index => $letter) {
        $part = str_repeat($letter, MEGABYTE);
        sendPart($run, 'log', $index * MEGABYTE, $part)->assertOk();
        $sent .= $part;
    }

    sendPart($run, 'log', 11 * MEGABYTE, 'the end')->assertOk()->assertExactJson(['bytes' => 11 * MEGABYTE + 7]);
    $sent .= 'the end';
    // The same part again changes nothing in a cut log.
    sendPart($run, 'log', 11 * MEGABYTE, 'the end')->assertOk();

    expect(storedFile($run, 'log.txt') === substr($sent, 0, 5 * MEGABYTE) . LOG_CUT . substr($sent, -5 * MEGABYTE))->toBeTrue()
        ->and($run->refresh()->log_bytes)->toBe(11 * MEGABYTE + 7);
});

it('never leaves a log without its file while it cuts it', function (): void {
    $run = apiRun();
    foreach (range(0, 9) as $index) {
        sendPart($run, 'log', $index * MEGABYTE, str_repeat('a', MEGABYTE))->assertOk();
    }
    $path = app(MacRunFiles::class)->folder($run) . '/log.txt';
    File::partialMock()->shouldReceive('move')->andReturnUsing(function (string $from, string $to) use ($path): bool {
        $moved = rename($from, $to);
        expect(file_exists($path))->toBeTrue();

        return $moved;
    });

    sendPart($run, 'log', 10 * MEGABYTE, 'the end')->assertOk();

    expect(File::glob("{$path}.*"))->toBe([]);
});

it('refuses a part over its limit and stores nothing', function (string $kind, int $limit): void {
    $run = apiRun();

    sendPart($run, $kind, 0, zeroBytes($limit + 1))->assertStatus(413)->assertJsonPath('error', 'payload_too_large');

    expect($run->refresh()->{"{$kind}_bytes"})->toBe(0)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([]);
})->with([['log', MEGABYTE], ['results', 32 * MEGABYTE]]);

it('refuses results over 500 MB in total and leaves the file as it was', function (): void {
    $run = apiRun(attributes: ['results_bytes' => 500 * MEGABYTE - 4]);
    Storage::disk('artifacts')->put($run->folder() . '/results.tar.gz', 'untouched');

    sendPart($run, 'results', 500 * MEGABYTE - 4, 'hello')->assertStatus(413)->assertJsonPath('error', 'results_too_large');

    expect(storedFile($run, 'results.tar.gz'))->toBe('untouched')
        ->and($run->refresh()->results_bytes)->toBe(500 * MEGABYTE - 4);
});

it('knows no run of another Mac', function (string $method, string $call): void {
    $run = apiRun(BuildMac::factory()->create());

    asMac($method, "runs/{$run->id}/{$call}")->assertNotFound()->assertJsonPath('error', 'not_found');

    expect($run->refresh()->state)->toBe(MacRunState::Running);
})->with([['GET', 'files'], ['POST', 'log?offset=0'], ['POST', 'results?offset=0'], ['POST', 'finish']]);

it('tells the Mac to drop a run that ended', function (string $method, string $call): void {
    $run = apiRun();
    $run->update(['state' => MacRunState::Passed]);

    asMac($method, "runs/{$run->id}/{$call}", 'hello')->assertConflict()->assertJsonPath('error', 'run_ended');
})->with([['GET', 'files'], ['POST', 'log?offset=0'], ['POST', 'results?offset=0']]);

it('writes nothing for a run that ended while its part arrived', function (): void {
    $run = apiRun();
    MacRun::query()->whereKey($run->id)->update(['state' => MacRunState::Stopped]);
    $body = fopen('php://memory', 'r+');
    fwrite($body, 'late');
    rewind($body);

    expect(fn () => app(MacRunFiles::class)->appendLog($run, 0, $body))->toThrow(HttpResponseException::class)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([]);
});

it('ends a run once and keeps the first outcome', function (): void {
    $run = apiRun();

    asMacJson("runs/{$run->id}/finish", ['state' => 'failed', 'exit_code' => 65, 'error' => 'The build failed.'])->assertNoContent();
    asMacJson("runs/{$run->id}/finish", ['state' => 'passed', 'exit_code' => 0])->assertNoContent();

    expect($run->refresh())->state->toBe(MacRunState::Failed)->exit_code->toBe(65)->error->toBe('The build failed.');
});

it('refuses an outcome that is not valid', function (array $data, string $field): void {
    $run = apiRun();

    asMacJson("runs/{$run->id}/finish", $data)->assertUnprocessable()->assertJsonStructure(['details' => ['errors' => [$field]]]);

    expect($run->refresh()->state)->toBe(MacRunState::Running);
})->with([
    'no state' => [[], 'state'],
    'a state of the line' => [['state' => 'waiting'], 'state'],
    'an exit code in words' => [['state' => 'failed', 'exit_code' => 'one'], 'exit_code'],
    'a long error' => [['state' => 'failed', 'error' => str_repeat('a', 2001)], 'error'],
    'an exit code above 32 bits' => [['state' => 'failed', 'exit_code' => 2147483648], 'exit_code'],
    'an exit code below 32 bits' => [['state' => 'failed', 'exit_code' => -2147483649], 'exit_code'],
]);

it('answers 503 without a report to the error tracker while the line is busy', function (string $call): void {
    $run = apiRun();
    Cache::lock('mac-line', 30)->get();
    Sleep::fake(syncWithCarbon: true);
    Exceptions::fake();

    asMacJson(str_replace('{run}', (string) $run->id, $call), apiReport(['state' => 'passed']))
        ->assertServiceUnavailable()
        ->assertJsonPath('error', 'unavailable');

    Exceptions::assertNothingReported();
})->with(['report', 'runs/{run}/finish']);

it('accepts the lowest and highest exit code', function (int $exitCode): void {
    $run = apiRun();

    asMacJson("runs/{$run->id}/finish", ['state' => 'failed', 'exit_code' => $exitCode])->assertNoContent();

    expect($run->refresh()->exit_code)->toBe($exitCode);
})->with([-2147483648, 2147483647]);

it('takes a part only as raw bytes', function (string $kind, string $type): void {
    $run = apiRun();

    asMac('POST', "runs/{$run->id}/{$kind}?offset=0", 'hello', ['CONTENT_TYPE' => $type])
        ->assertStatus(415)
        ->assertJsonPath('error', 'unsupported_media_type');

    expect($run->refresh()->{"{$kind}_bytes"})->toBe(0)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([]);
})->with(['log', 'results'])->with(['multipart/form-data; boundary=x', 'application/json', 'application/x-www-form-urlencoded', '']);

it('knows no archive that is not on the disk', function (): void {
    $run = apiRun();

    asMac('GET', "runs/{$run->id}/files")->assertNotFound()->assertJsonPath('error', 'not_found');
});

it('tells the Mac to drop a run whose archive went away as it ended', function (): void {
    $run = apiRun();
    MacRun::query()->whereKey($run->id)->update(['state' => MacRunState::Stopped]);

    try {
        app(MacRunFiles::class)->archivePath($run);
        $this->fail('The archive path was given.');
    } catch (HttpResponseException $exception) {
        expect($exception->getResponse()->getStatusCode())->toBe(409)
            ->and($exception->getResponse()->getContent())->toContain('run_ended');
    }
});

/** @return string bytes in which every position is different from its neighbours, so a shifted copy shows */
function numberedBytes(int $length): string
{
    return substr(implode(',', range(1, intdiv($length, 6) + 200_000)), 0, $length);
}

function cutLog(string $sent): string
{
    return substr($sent, 0, 5 * MEGABYTE) . LOG_CUT . substr($sent, -5 * MEGABYTE);
}

/** Sends the bytes of `$sent` from `$from` to `$to` as one part. */
function sendLogRange(MacRun $run, string $sent, int $from, int $to): TestResponse
{
    return sendPart($run, 'log', $from, substr($sent, $from, $to - $from))->assertOk()->assertExactJson(['bytes' => $to]);
}

/** A run whose log holds the first `$bytes` bytes of `$sent`. */
function runWithLog(string $sent, int $bytes): MacRun
{
    $run = apiRun();

    for ($from = 0; $from < $bytes; $from += MEGABYTE) {
        sendLogRange($run, $sent, $from, min($from + MEGABYTE, $bytes));
    }

    return $run;
}

it('cuts a log of parts that do not line up', function (): void {
    $sent = numberedBytes(12 * MEGABYTE);
    $run = runWithLog($sent, 9 * MEGABYTE + 700_000);
    $straddled = 9 * MEGABYTE + 1_400_000;

    sendLogRange($run, $sent, 9 * MEGABYTE + 700_000, $straddled);
    expect(storedFile($run, 'log.txt') === cutLog(substr($sent, 0, $straddled)))->toBeTrue();

    sendLogRange($run, $sent, $straddled - 1000, $straddled + 500_000);
    expect(storedFile($run, 'log.txt') === cutLog(substr($sent, 0, $straddled + 500_000)))->toBeTrue()
        ->and(Storage::disk('artifacts')->allFiles())->toHaveCount(1);
});

it('starts again from the counted log when the count of a cut was not committed', function (int $counted, int $lost, int $retried): void {
    $sent = numberedBytes(12 * MEGABYTE);
    $run = runWithLog($sent, $counted);

    try {
        DB::transaction(function () use ($run, $sent, $counted, $lost): void {
            sendLogRange($run, $sent, $counted, $counted + $lost);

            throw new RuntimeException('The commit fails.');
        });
    } catch (RuntimeException) {
    }

    expect($run->refresh()->log_bytes)->toBe($counted);
    sendLogRange($run, $sent, $counted, $counted + $retried);

    $whole = substr($sent, 0, $counted + $retried);
    expect(storedFile($run, 'log.txt') === (strlen($whole) > 10 * MEGABYTE ? cutLog($whole) : $whole))->toBeTrue();
})->with([
    'the first cut, sent again' => [10 * MEGABYTE - 1000, 500_000, 500_000],
    'the first cut, then a part that does not cut' => [10 * MEGABYTE - 1000, 500_000, 800],
    'a later cut, then a longer part' => [10 * MEGABYTE + 500_000, 300_000, 700_000],
]);
