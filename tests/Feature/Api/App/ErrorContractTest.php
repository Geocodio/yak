<?php

use App\Exceptions\ThreadActionRefused;
use App\Http\Middleware\ClientProtocol;
use App\Models\Device;
use App\Models\Thread;
use App\Services\Devices\DeviceTokens;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

beforeEach(function () {
    Route::middleware(['web', 'client.protocol:app'])->withoutMiddleware(ClientProtocol::WITHOUT_WEB_STATE)->group(function () {
        Route::get('/api/app/v1/test-db-down', fn () => throw new QueryException('mysql', 'select secret from x', [], new PDOException('SQLSTATE[HY000] [2002]')));
        Route::post('/api/app/v1/test-post', fn () => response()->json(['ok' => true]));
        Route::get('/api/app/v1/test-forbidden', fn () => throw new AuthorizationException);
        Route::get('/api/app/v1/test-denied', fn () => throw new AccessDeniedHttpException);
        Route::get('/api/app/v1/test-abort-403', fn () => abort(403));
        Route::get('/api/app/v1/test-auth', fn () => throw new AuthenticationException);
        Route::post('/api/app/v1/test-validate', fn (Request $request) => $request->validate(['name' => 'required']));
        Route::get('/api/app/v1/test-boom', fn () => throw new RuntimeException('secret detail'));
        Route::get('/api/app/v1/test-conflict', fn () => throw new ConflictHttpException);
        Route::get('/api/app/v1/test-model-missing', fn () => throw new ModelNotFoundException);
        Route::get('/api/app/v1/test-throttled', fn () => response()->json(['ok' => true]))->middleware('throttle:1,1');
        Route::get('/api/app/v1/test-task-refuse', fn () => throw ThreadActionRefused::because(ThreadActionRefused::TASK_NOT_RETRYABLE, 'This task cannot be retried right now.'));
        Route::get('/api/app/v1/test-github-down', fn () => throw new ThreadActionRefused(ThreadActionRefused::GITHUB_UNAVAILABLE, 'Failed to fetch PR from GitHub.', [], 503));
    });
    Route::middleware(['web', 'client.protocol:cli'])->withoutMiddleware(ClientProtocol::WITHOUT_WEB_STATE)->group(function () {
        Route::get('/api/cli/v1/test-forbidden', fn () => throw new AuthorizationException);
        Route::get('/api/cli/v1/test-auth', fn () => throw new AuthenticationException);
    });
});

/** Failed checks already counted for this address, so a test needs only the requests around the limit. */
function appFailedChecks(string $address, int $count): void
{
    RateLimiter::increment("device-token-failures:{$address}", amount: $count);
}

it('renders each failure in the client error shape, without a cookie', function () {
    $headers = ['X-Yak-Protocol' => '1'];

    $this->getJson('/api/app/v1/test-missing', $headers)->assertNotFound()->assertExactJson(['error' => 'not_found', 'message' => 'Not found.']);
    $this->postJson('/api/app/v1/test-validate', [], $headers)->assertStatus(422)->assertJsonPath('error', 'validation_failed')->assertJsonStructure(['details' => ['errors' => ['name']]]);
    foreach (['test-forbidden', 'test-denied', 'test-abort-403'] as $path) {
        $this->getJson("/api/app/v1/{$path}", $headers)->assertForbidden()->assertExactJson(['error' => 'forbidden', 'message' => 'You do not have access to this.']);
    }
    $this->getJson('/api/app/v1/test-auth', $headers)->assertUnauthorized()->assertExactJson(['error' => 'unauthenticated', 'message' => 'Pair this device with Yak again.']);
    $this->getJson('/api/cli/v1/test-auth', $headers)->assertUnauthorized()->assertExactJson(['error' => 'unauthenticated', 'message' => 'Sign in with yak login.']);
    $this->getJson('/api/cli/v1/test-forbidden', $headers)->assertForbidden()->assertJsonPath('error', 'forbidden');
    $this->getJson('/api/app/v1/test-task-refuse', $headers)->assertStatus(409)->assertExactJson(['error' => 'task_not_retryable', 'message' => 'This task cannot be retried right now.']);
    $this->getJson('/api/app/v1/test-github-down', $headers)->assertStatus(503)->assertJsonPath('error', 'github_unavailable');
    $this->getJson('/api/app/v1/test-throttled', $headers)->assertOk();
    $this->getJson('/api/app/v1/test-throttled', $headers)->assertStatus(429)->assertJsonPath('error', 'rate_limited')->assertHeader('Retry-After');
    expect($this->postJson('/api/app/v1/test-post', [], $headers)->assertOk()->headers->getCookies())->toBeEmpty();
});

it('never shows HTML, SQL or the detail of a failure, whatever the Accept header', function () {
    $database = $this->get('/api/app/v1/test-db-down', ['X-Yak-Protocol' => '1'])
        ->assertStatus(503)->assertExactJson(['error' => 'unavailable', 'message' => 'Yak cannot answer right now. Try again in a moment.']);
    $this->get('/api/app/v1/test-boom', ['X-Yak-Protocol' => '1'])
        ->assertStatus(500)->assertExactJson(['error' => 'server_error', 'message' => 'Yak could not handle this request. Try again.'])
        ->assertHeader('X-Yak-Protocol', (string) config('yak.app.protocol'));

    expect($database->getContent())->not->toContain('SQLSTATE');
    expect($database->getContent())->not->toContain('select');
});

it('answers routing and HTTP errors in the error shape with the protocol headers', function () {
    foreach ([
        ['/api/app/v1/device/pair', 405, 'method_not_allowed'],
        ['/api/app/v1/nope', 404, 'not_found'],
        ['/api/app/v1/test-conflict', 409, 'conflict'],
        ['/api/app/v1/test-model-missing', 404, 'not_found'],
    ] as [$uri, $status, $error]) {
        $response = $this->getJson($uri, ['X-Yak-Protocol' => '1'])
            ->assertStatus($status)->assertJsonPath('error', $error)->assertJsonStructure(['error', 'message'])
            ->assertHeader('X-Yak-Protocol', (string) config('yak.app.protocol'))->assertHeader('X-Yak-Min-Protocol', (string) config('yak.app.min_protocol'));
        expect($response->headers->get('Content-Type'))->toContain('application/json');
    }

    $this->getJson('/api/cli/v1/device/token', ['X-Yak-Protocol' => '1'])->assertStatus(405)->assertJsonPath('error', 'method_not_allowed')
        ->assertHeader('X-Yak-Protocol', (string) config('yak.cli.protocol'));
});

it('stamps the protocol headers on discovery, 426 and 413, and nowhere outside the client APIs', function () {
    $this->getJson('/api/app/v1/instance')->assertOk()->assertHeader('X-Yak-Protocol', (string) config('yak.app.protocol'));
    $this->getJson('/api/app/v1/me', ['X-Yak-Protocol' => '0'])->assertStatus(426)->assertHeader('X-Yak-Min-Protocol', (string) config('yak.app.min_protocol'));
    $this->call('POST', '/api/app/v1/device/code', [], [], [], ['CONTENT_LENGTH' => 1024 ** 4, 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_YAK_PROTOCOL' => '1'])
        ->assertStatus(413)->assertJsonPath('error', 'payload_too_large')->assertHeader('X-Yak-Protocol')->assertHeader('X-Yak-Min-Protocol');
    expect($this->get('/up')->headers->has('X-Yak-Protocol'))->toBeFalse();
});

it('refuses the 61st failed token check of an address, and never a valid token', function (string $uri, string $kind) {
    $token = app(DeviceTokens::class)->generate();
    ($kind === 'phone' ? Device::factory()->phone() : Device::factory())->create(['token_hash' => app(DeviceTokens::class)->hash($token)]);
    $valid = ['X-Yak-Protocol' => '1', 'Authorization' => "Bearer {$token}"];
    $bad = ['X-Yak-Protocol' => '1', 'Authorization' => 'Bearer ' . app(DeviceTokens::class)->generate()];

    $this->getJson($uri, $valid)->assertOk();
    expect(RateLimiter::attempts('device-token-failures:127.0.0.1'))->toBe(0);
    appFailedChecks('127.0.0.1', 59);
    $this->getJson($uri, $bad)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');

    $this->getJson($uri, $bad)->assertStatus(429)->assertJsonPath('error', 'rate_limited')->assertHeader('Retry-After');
    $this->getJson($uri, $valid)->assertOk();
})->with([['/api/app/v1/me', 'phone'], ['/api/cli/v1/me', 'computer']]);

it('counts failures by the forwarded client address only from a trusted proxy', function () {
    $bad = ['X-Yak-Protocol' => '1', 'Authorization' => 'Bearer ' . app(DeviceTokens::class)->generate()];
    $from = fn (string $remote, string $client) => $this->withServerVariables(['REMOTE_ADDR' => $remote])->getJson('/api/app/v1/me', $bad + ['X-Forwarded-For' => $client]);
    appFailedChecks('203.0.113.10', 60);
    appFailedChecks('198.51.100.7', 60);

    $from('127.0.0.1', '203.0.113.10')->assertStatus(429);
    $from('127.0.0.1', '203.0.113.11')->assertUnauthorized();
    // An untrusted peer cannot choose its address: the spoofed value still counts against its own.
    $from('198.51.100.7', '203.0.113.200')->assertStatus(429);
});

it('limits instance discovery to 60 a minute per address', function () {
    foreach (range(1, 60) as $ignored) {
        $this->getJson('/api/app/v1/instance')->assertOk();
    }

    $this->getJson('/api/app/v1/instance')->assertStatus(429)->assertJsonPath('error', 'rate_limited')->assertHeader('X-Yak-Protocol');
});

it('binds a numeric thread id by primary key on the CLI API only', function () {
    $thread = Thread::factory()->create();

    foreach (['cli', 'app'] as $api) {
        Route::middleware(['web'])->withoutMiddleware(ClientProtocol::WITHOUT_WEB_STATE)->get("/api/{$api}/v1/test-bind/{thread}", fn (Thread $thread) => response()->json(['id' => $thread->id]));
    }

    $this->getJson("/api/cli/v1/test-bind/{$thread->id}", ['X-Yak-Protocol' => '1'])->assertOk()->assertJsonPath('id', $thread->id);
    $this->getJson("/api/app/v1/test-bind/{$thread->id}", ['X-Yak-Protocol' => '1'])->assertNotFound();
});
