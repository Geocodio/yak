<?php

use App\DataTransferObjects\ResolvedAccount;
use App\Enums\DeviceKind;
use App\Enums\ThreadShareMode;
use App\Jobs\Threads\GrantThreadSecretJob;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\Device;
use App\Models\ProjectFile;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadAllowance;
use App\Models\ThreadSecret;
use App\Models\ThreadSecretRequest;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadSharing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * @return array{user: User, device: Device, thread: Thread, session: array<string, mixed>}
 */
function embedWorld(): array
{
    [$user, $device] = embedPhone();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);

    return ['user' => $user, 'device' => $device, 'thread' => $thread, 'session' => embedSessionData($user, $device)];
}

beforeEach(fn () => $this->withoutVite());

it('opens the thread page for the phone user and lets the session read what the web session reads', function () {
    Http::fake();
    ['user' => $user, 'thread' => $thread, 'session' => $session] = embedWorld();
    actingAsEmbed($session);
    $page = $this->get('/app/embed/threads/' . $thread->public_id)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Threads/Show')
            ->where('auth.user.id', $user->id)
            ->where('embed', ['bridge' => 1])
            ->where('threadList', null)
            ->where('nav', null)
            ->where('setup', null)
            ->where('operationsPanel', null)
            ->missing('hasAsk'));
    expect($page->headers->get('Cache-Control'))->toContain('no-store')
        ->and($page->headers->get('Referrer-Policy'))->toBe('same-origin')
        ->and(Auth::getDefaultDriver())->toBe('web');

    $reads = ['events' => 200, 'events/1' => 404, 'local-turns' => null, 'runs/1/log' => 404, 'tasks/zzzzzzzz/log' => 404, 'co-owner/candidates' => null, 'stack' => 200];
    $embed = [];
    foreach ($reads as $read => $status) {
        actingAsEmbed($session);
        $embed[$read] = $this->get("/threads/{$thread->public_id}/{$read}")->status();
        expect($embed[$read])->not->toBe(401, $read)->not->toBe(419, $read);
        if ($status === 200) {
            expect($embed[$read])->toBe(200, $read);
        }
    }

    // The embed layer is transparent: the same requests on a normal web session answer the same.
    Auth::forgetGuards();
    $this->flushSession()->flushHeaders();
    $this->actingAs($user);
    foreach (array_keys($reads) as $read) {
        expect($this->get("/threads/{$thread->public_id}/{$read}")->status())->toBe($embed[$read], $read);
    }
});

/** The null broadcaster answers 200 to any channel, so these tests run on the real reverb signing path. */
function useRealBroadcaster(): void
{
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    Broadcast::purge();
    require base_path('routes/channels.php');
}

it('authorizes the channels of a thread the embed user sees and refuses those of a hidden one', function () {
    useRealBroadcaster();
    ['thread' => $thread, 'session' => $session] = embedWorld();
    $hidden = privateThreadOf(User::factory()->create());

    foreach (['private-thread.', 'presence-thread-presence.', 'presence-thread-viewing.'] as $prefix) {
        actingAsEmbed($session);
        $response = $this->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $prefix . $thread->public_id])->assertOk();
        expect($response->json('auth'))->toStartWith('test-key:');

        actingAsEmbed($session);
        $this->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $prefix . $hidden->public_id])->assertForbidden();
    }
});

it('lets the session press every card action', function () {
    Http::fake();
    ['thread' => $thread, 'session' => $session] = embedWorld();
    $actions = [
        'clarification-answers' => ['answers' => []], 'repository-answer' => [], 'co-owner/approve' => [], 'co-owner/request-changes' => ['feedback' => 'x'],
        'co-owner/reject' => [], 'co-owner/withdraw' => [], 'co-owner/check-access' => [], 'co-owner/decline' => [], 'retry' => [], 'cancel' => [],
        'move' => ['repo' => 'nope'], 'retry-render' => [], 'continue' => [], 'restore/retry' => [], 'seen' => [], 'ci/rerun' => [], 'ci/sync-branch' => [], 'ci/refresh' => [],
        'usage-limit/check' => [], 'claude/try-now' => [], 'stop' => [], 'walkthrough/skip-filming' => [],
    ];

    foreach ($actions as $action => $payload) {
        actingAsEmbed($session);
        expect($this->post("/threads/{$thread->public_id}/{$action}", $payload)->status())->toBeLessThan(400, $action);
    }

    actingAsEmbed($session);
    expect($this->get("/threads/{$thread->public_id}/pull-requests")->status())->toBeLessThan(400);
});

it('lets a phone answer a held step, take an allowance back and settle a settings change', function () {
    Http::fake();
    Queue::fake();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'kill');
    app(ClaudeAccountResolver::class)->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(ClaudeAccount::factory()->create(), 'sonnet', null));
    ['user' => $user, 'thread' => $thread, 'session' => $session] = embedWorld();
    $user->forceFill(['github_id' => 901])->save();
    $repository = Repository::query()->where('slug', $thread->repo)->first() ?? Repository::factory()->create(['slug' => $thread->repo]);
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $user), 'write');
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);
    $allowance = ThreadAllowance::query()->create(['thread_id' => $thread->id, 'scope' => 'run npm publish', 'user_id' => $user->id]);
    $content = '{"permissions":{"allow":["Bash(curl:*)"]}}';
    $thread->forceFill(['settings_baseline' => ['project' => 'absent'], 'settings_changed_at' => now(), 'settings_stop' => ['file' => '/workspace/.claude/settings.json', 'content' => $content, 'isAbsent' => false, 'isTooLarge' => false, 'toolUseId' => null, 'threadId' => $thread->id, 'at' => now()->toIso8601String(), 'inspection' => null]])->save();
    actingAsEmbed($session);

    $this->postJson("/threads/{$thread->public_id}/holds/{$hold->public_id}/answer", ['hold_ids' => [$hold->public_id], 'answer' => 'dont_allow'])->assertSuccessful();
    $this->deleteJson("/threads/{$thread->public_id}/allowances/{$allowance->getRouteKey()}")->assertNoContent();
    $this->postJson("/threads/{$thread->public_id}/settings/accept", ['hash' => hash('sha256', $content)])->assertSuccessful();
    $this->postJson("/threads/{$thread->public_id}/settings/reset")->assertRedirect();
});

it('lets the phone app answer the card for a key and take a key back', function () {
    Queue::fake();
    ['user' => $user, 'thread' => $thread, 'session' => $session] = embedWorld();
    $cards = ThreadSecretRequest::factory()->count(2)->create(['thread_id' => $thread->id, 'user_id' => $user->id]);
    $secret = ThreadSecret::factory()->create(['root_thread_id' => $thread->id, 'user_id' => $user->id]);
    actingAsEmbed($session);

    $this->postJson("/threads/{$thread->public_id}/secret-requests/{$cards[0]->id}/item", ['item_id' => 'item1'])->assertRedirect();
    $this->postJson("/threads/{$thread->public_id}/secret-requests/{$cards[0]->id}/approval", ['source' => 'paste', 'value' => 'real-key-123456', 'hosts' => ['api.postmarkapp.com'], 'audience' => 'person'])->assertRedirect();
    $this->deleteJson("/threads/{$thread->public_id}/secret-requests/{$cards[1]->id}")->assertRedirect();
    $this->deleteJson("/threads/{$thread->public_id}/secrets/{$secret->id}")->assertRedirect();

    Queue::assertPushed(GrantThreadSecretJob::class);
    expect($cards[1]->refresh()->state)->toBe('declined')->and($secret->refresh()->ended_at)->not->toBeNull();
});

it('serves the walkthrough videos, screenshots and thumbnails of a thread to an embed session', function () {
    Storage::fake('artifacts');
    ['thread' => $thread, 'session' => $session] = embedWorld();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $video = Artifact::factory()->video()->create(['yak_task_id' => $task->id]);
    $thumbnail = Artifact::factory()->screenshot()->create(['yak_task_id' => $task->id, 'role' => 'thumbnail']);

    foreach ([$video, $thumbnail] as $artifact) {
        Storage::disk('artifacts')->put($artifact->disk_path, 'bytes');
    }

    actingAsEmbed($session);
    $this->get($video->signedUrl())->assertOk();
    $this->get((string) $thumbnail->publicUrl())->assertOk();
});

it('opens a file that Claude gave the project of the thread for an embed session', function () {
    Storage::fake('artifacts');
    ['thread' => $thread, 'session' => $session] = embedWorld();
    $file = ProjectFile::factory()->containing('The plan')->create(['name' => 'plan.txt', 'thread_id' => $thread->id]);
    $thread->update(['project_id' => $file->project_id]);

    actingAsEmbed($session);
    $this->get(route('projects.files.show', [$file->project, $file]))->assertOk()->assertHeader('Content-Security-Policy');
});

it('lets a share recipient reach a card action and hides the thread from a stranger', function () {
    ['thread' => $thread] = embedWorld();
    [$recipient, $device] = embedPhone();
    [$stranger, $strangerDevice] = embedPhone();
    app(ThreadSharing::class)->apply($thread, $thread->creator ?? User::query()->find($thread->created_by_user_id), ThreadShareMode::People, [$recipient->id]);

    actingAsEmbed(embedSessionData($recipient, $device));
    expect($this->post('/threads/' . $thread->public_id . '/retry')->getStatusCode())->not->toBeIn([403, 404, 500]);

    actingAsEmbed(embedSessionData($stranger, $strangerDevice));
    $this->post('/threads/' . $thread->public_id . '/retry')->assertNotFound();
});

it('hides a private thread of someone else', function () {
    ['session' => $session] = embedWorld();
    $private = privateThreadOf(User::factory()->create());

    actingAsEmbed($session);
    $this->get('/app/embed/threads/' . $private->public_id)->assertNotFound();

    actingAsEmbed($session);
    $this->get('/app/embed/threads/zzzzzzzz')->assertNotFound();
});

it('ends the session when the phone, the user, the clock or its data no longer back it', function (string $reason, Closure $breakIt) {
    ['user' => $user, 'device' => $device, 'thread' => $thread, 'session' => $session] = embedWorld();
    $file = captureYakLog();
    $session = $breakIt->call($this, $session, $device, $user);

    actingAsEmbed($session);
    $this->get('/app/embed/threads/' . $thread->public_id)->assertUnauthorized();

    expect(session()->has('app_embed'))->toBeFalse()
        ->and(session()->has(Auth::guard('app-embed')->getName()))->toBeFalse()
        ->and((string) file_get_contents($file))->toContain('app_embed.ended')->toContain("\"reason\":\"{$reason}\"");
})->with([
    'revoked phone' => ['revoked', function (array $session, Device $device): array {
        $device->forceFill(['revoked_at' => now()])->save();

        return $session;
    }],
    'device that is no phone' => ['revoked', function (array $session, Device $device): array {
        $device->forceFill(['kind' => DeviceKind::Computer])->save();

        return $session;
    }],
    'at the absolute expiry' => ['expired', function (array $session): array {
        $session['app_embed']['expires_at'] = now()->getTimestamp();

        return $session;
    }],
    'deleted user' => ['user_gone', function (array $session, Device $device, User $user): array {
        // The device row goes with its user, so the session names a phone of somebody else.
        [, $other] = embedPhone();
        $session['app_embed']['device_id'] = $other->id;
        $device->delete();
        $user->delete();

        return $session;
    }],
    'device of another user' => ['user', function (array $session): array {
        [, $other] = embedPhone();
        $session['app_embed']['device_id'] = $other->id;

        return $session;
    }],
    'lost embed data' => ['invalid', function (array $session): array {
        unset($session['app_embed']);

        return $session;
    }],
]);

it('answers an ended session with JSON for a fetch', function () {
    ['device' => $device, 'thread' => $thread, 'session' => $session] = embedWorld();
    $device->forceFill(['revoked_at' => now()])->save();

    actingAsEmbed($session);
    $this->getJson('/threads/' . $thread->public_id . '/events')->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
});

it('cannot call the app or CLI API with the cookie, and a web session cannot open the embed page', function () {
    ['user' => $user, 'thread' => $thread, 'session' => $session] = embedWorld();
    $this->get('/app/embed/threads/' . $thread->public_id)->assertUnauthorized();

    foreach (['/api/app/v1/me', '/api/app/v1/threads', '/api/cli/v1/me'] as $uri) {
        actingAsEmbed($session);
        $response = $this->getJson($uri, ['X-Yak-Protocol' => '1'])->assertUnauthorized();
        expect($response->headers->getCookies())->toBeEmpty();
    }

    $this->flushSession()->flushHeaders();
    $this->actingAs($user)->get('/app/embed/threads/' . $thread->public_id)->assertUnauthorized();
});

it('rewrites a redirect to a thread into the embed thread', function (string $location, string $expected) {
    Route::middleware('web')->get('/embed-redirect-probe', fn () => redirect($location))->name('shared-files.show');
    ['session' => $session] = embedWorld();

    actingAsEmbed($session);
    $this->get('/embed-redirect-probe')->assertRedirect($expected);
})->with([
    'relative' => ['/threads/d0e515ef', 'http://localhost/app/embed/threads/d0e515ef'],
    'absolute' => ['http://localhost/threads/d0e515ef', 'http://localhost/app/embed/threads/d0e515ef'],
    'other host stays' => ['https://other.example.com/threads/d0e515ef', 'https://other.example.com/threads/d0e515ef'],
    'other path stays' => ['/threads/d0e515ef/files', 'http://localhost/threads/d0e515ef/files'],
]);

it('blocks the sending of messages and the settings pages', function () {
    ['thread' => $thread, 'session' => $session] = embedWorld();

    foreach ([['POST', "/threads/{$thread->public_id}/messages"], ['GET', "/threads/{$thread->public_id}"], ['GET', '/settings/devices'], ['GET', '/login'], ['GET', '/auth/google']] as [$method, $uri]) {
        actingAsEmbed($session);
        expect($this->call($method, $uri)->status())->toBe(404, $uri);
    }
});

it('lets a new hand-off replace a live embed session', function () {
    ['device' => $device, 'session' => $session] = embedWorld();
    $headers = phoneHeadersFor($device->user);
    $code = mintEmbedCode($headers);

    actingAsEmbed($session);
    $this->withHeader('User-Agent', EMBED_USER_AGENT)->post('http://localhost/app/embed/session', ['code' => $code])->assertStatus(303);
});

it('leaves a normal web session alone', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);

    $this->actingAs($user)->get(route('settings.devices'))->assertOk();
    $this->get(route('threads.show', $thread))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('embed', null)->has('threadList')->has('nav.activeTaskCount')->has('nav.needsYouCount'));
    expect(Auth::getDefaultDriver())->toBe('web');
});

it('lets an embed session read the log of an agent of a visible thread, and nothing else about agents', function () {
    ['thread' => $thread, 'session' => $session] = embedWorld();
    $agent = ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'aone']);

    actingAsEmbed($session);
    $embed = $this->getJson("/threads/{$thread->public_id}/agents/{$agent->task_id}/log")->assertOk();

    Auth::forgetGuards();
    $this->flushSession()->flushHeaders();
    $web = $this->actingAs(User::query()->findOrFail($thread->created_by_user_id))->getJson("/threads/{$thread->public_id}/agents/{$agent->task_id}/log");

    expect($embed->json())->toBe($web->json());
});

it('keeps the logs of other agents and the stop buttons closed to an embed session', function () {
    ['thread' => $thread, 'session' => $session] = embedWorld();
    $agent = ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'aone']);
    $other = ThreadAgent::factory()->create(['thread_id' => Thread::factory()->create(['created_by_user_id' => $thread->created_by_user_id])->id, 'task_id' => 'aother']);
    $hidden = ThreadAgent::factory()->create(['thread_id' => privateThreadOf(User::factory()->create())->id, 'task_id' => 'ahidden']);

    foreach ([
        ['GET', "/threads/{$thread->public_id}/agents/{$other->task_id}/log"],
        ['GET', "/threads/{$hidden->thread->public_id}/agents/{$hidden->task_id}/log"],
        ['POST', "/threads/{$thread->public_id}/agents/stop"],
        ['POST', "/threads/{$thread->public_id}/agents/{$agent->task_id}/stop"],
    ] as [$method, $uri]) {
        actingAsEmbed($session);
        expect($this->json($method, $uri)->status())->toBe(404, $uri);
    }

    expect($agent->refresh()->stop_requested_at)->toBeNull();
});
