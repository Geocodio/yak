<?php

use App\DataTransferObjects\ResolvedAccount;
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
use App\Support\AppEmbedRoutes;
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

it('opens the thread page, events and broadcasting auth', function (string $name, string $template, bool $isOk) {
    Http::fake();
    ['user' => $user, 'thread' => $thread, 'session' => $session] = embedWorld();
    $uri = str_replace('{thread}', $thread->public_id, $template);

    actingAsEmbed($session);
    $embed = $this->get($uri);

    expect($embed->status())->not->toBe(401)->not->toBe(419);

    if ($isOk) {
        $embed->assertOk();
    }

    if ($name === 'app.embed.threads.show') {
        return;
    }

    // The embed layer is transparent: the same request on a normal web session answers the same.
    Auth::forgetGuards();
    $this->flushSession()->flushHeaders();
    $web = $this->actingAs($user)->get($uri);

    expect($embed->status())->toBe($web->status());
})->with([
    'page' => ['app.embed.threads.show', '/app/embed/threads/{thread}', true],
    'events' => ['threads.events.index', '/threads/{thread}/events', true],
    'event' => ['threads.events.show', '/threads/{thread}/events/1', false],
    'local turns' => ['threads.local-turns', '/threads/{thread}/local-turns', false],
    'run log' => ['threads.runs.log', '/threads/{thread}/runs/1/log', false],
    'task log' => ['threads.tasks.log', '/threads/{thread}/tasks/zzzzzzzz/log', false],
    'candidates' => ['threads.co-owner.candidates', '/threads/{thread}/co-owner/candidates', false],
    'stack' => ['threads.stack.show', '/threads/{thread}/stack', true],
]);

it('renders the thread page for the phone user on the embed guard', function () {
    ['user' => $user, 'thread' => $thread, 'session' => $session] = embedWorld();

    actingAsEmbed($session);
    $this->get('/app/embed/threads/' . $thread->public_id)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Threads/Show')->where('auth.user.id', $user->id)->missing('hasAsk'));

    expect(Auth::getDefaultDriver())->toBe('web');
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

it('authorizes the own thread channels of an embed session', function (string $channelPrefix) {
    useRealBroadcaster();
    ['thread' => $thread, 'session' => $session] = embedWorld();
    $channel = $channelPrefix . $thread->public_id;

    actingAsEmbed($session);
    $response = $this->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel])->assertOk();

    expect($response->json('auth'))->toStartWith('test-key:');
})->with(['private-thread.', 'presence-thread-presence.', 'presence-thread-viewing.']);

it('refuses a thread hidden from the embed user on its channels', function (string $channelPrefix) {
    useRealBroadcaster();
    ['session' => $session] = embedWorld();
    $hidden = privateThreadOf(User::factory()->create());

    actingAsEmbed($session);
    $this->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channelPrefix . $hidden->public_id])->assertForbidden();
})->with(['private-thread.', 'presence-thread-presence.', 'presence-thread-viewing.']);

it('runs card actions with drive rights', function (string $name, string $method, string $template, array $payload) {
    Http::fake();
    ['user' => $user, 'thread' => $thread, 'session' => $session] = embedWorld();
    $uri = str_replace('{thread}', $thread->public_id, $template);

    actingAsEmbed($session);
    $embed = $this->call($method, $uri, $payload);

    expect($embed->status())->not->toBe(404)->not->toBe(401)->not->toBe(403)->not->toBe(419);

    Auth::forgetGuards();
    $this->flushSession()->flushHeaders();
    expect($embed->status())->toBe($this->actingAs($user)->call($method, $uri, $payload)->status());
})->with([
    ['threads.clarification-answers.store', 'POST', '/threads/{thread}/clarification-answers', ['answers' => []]],
    ['threads.repository-answer.store', 'POST', '/threads/{thread}/repository-answer', []],
    ['threads.co-owner.approve', 'POST', '/threads/{thread}/co-owner/approve', []],
    ['threads.co-owner.request-changes', 'POST', '/threads/{thread}/co-owner/request-changes', ['feedback' => 'x']],
    ['threads.co-owner.reject', 'POST', '/threads/{thread}/co-owner/reject', []],
    ['threads.co-owner.withdraw', 'POST', '/threads/{thread}/co-owner/withdraw', []],
    ['threads.co-owner.check-access', 'POST', '/threads/{thread}/co-owner/check-access', []],
    ['threads.co-owner.decline', 'POST', '/threads/{thread}/co-owner/decline', []],
    ['threads.retry', 'POST', '/threads/{thread}/retry', []],
    ['threads.cancel', 'POST', '/threads/{thread}/cancel', []],
    ['threads.move', 'POST', '/threads/{thread}/move', ['repo' => 'nope']],
    ['threads.retry-render', 'POST', '/threads/{thread}/retry-render', []],
    ['threads.continue', 'POST', '/threads/{thread}/continue', []],
    ['threads.restore.retry', 'POST', '/threads/{thread}/restore/retry', []],
    ['threads.seen', 'POST', '/threads/{thread}/seen', []],
    ['threads.ci.rerun', 'POST', '/threads/{thread}/ci/rerun', []],
    ['threads.ci.refresh', 'POST', '/threads/{thread}/ci/refresh', []],
    ['threads.usage-limit.check', 'POST', '/threads/{thread}/usage-limit/check', []],
    ['threads.claude.try-now', 'POST', '/threads/{thread}/claude/try-now', []],
    ['threads.pull-requests.show', 'GET', '/threads/{thread}/pull-requests', []],
]);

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

it('ends the session when the phone is revoked', function () {
    ['device' => $device, 'thread' => $thread, 'session' => $session] = embedWorld();
    $device->forceFill(['revoked_at' => now()])->save();

    actingAsEmbed($session);
    $this->get('/app/embed/threads/' . $thread->public_id)->assertUnauthorized();

    expect(session()->has('app_embed'))->toBeFalse()->and(session()->has(Auth::guard('app-embed')->getName()))->toBeFalse();
});

it('ends the session at the absolute expiry', function () {
    ['user' => $user, 'device' => $device, 'thread' => $thread] = embedWorld();
    $file = captureYakLog();

    actingAsEmbed(embedSessionData($user, $device, now()->addMinute()->getTimestamp()));
    $this->travel(2)->minutes();
    $this->get('/app/embed/threads/' . $thread->public_id)->assertUnauthorized();

    expect(session()->has('app_embed'))->toBeFalse()->and((string) file_get_contents($file))->toContain('app_embed.ended')->toContain('"reason":"expired"');
});

it('ends the session when the user is deleted', function () {
    ['user' => $user, 'thread' => $thread, 'session' => $session] = embedWorld();
    Device::query()->where('user_id', $user->id)->delete();
    $user->delete();

    actingAsEmbed($session);
    $this->get('/app/embed/threads/' . $thread->public_id)->assertUnauthorized();

    expect(session()->has('app_embed'))->toBeFalse();
});

it('ends the session when the device belongs to another user', function () {
    ['thread' => $thread, 'session' => $session] = embedWorld();
    [, $otherDevice] = embedPhone();
    $session['app_embed']['device_id'] = $otherDevice->id;

    actingAsEmbed($session);
    $this->get('/app/embed/threads/' . $thread->public_id)->assertUnauthorized();

    expect(session()->has('app_embed'))->toBeFalse();
});

it('ends a session that lost its embed data', function () {
    ['thread' => $thread, 'session' => $session] = embedWorld();
    unset($session['app_embed']);

    actingAsEmbed($session);
    $this->get('/app/embed/threads/' . $thread->public_id)->assertUnauthorized();

    expect(session()->has(Auth::guard('app-embed')->getName()))->toBeFalse();
});

it('answers an ended session with JSON for a fetch', function () {
    ['device' => $device, 'thread' => $thread, 'session' => $session] = embedWorld();
    $device->forceFill(['revoked_at' => now()])->save();

    actingAsEmbed($session);
    $this->getJson('/threads/' . $thread->public_id . '/events')->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
});

it('answers 401 with no login redirect when nobody is signed in on the embed page', function () {
    $this->get('/app/embed/threads/d0e515ef')->assertUnauthorized();
});

it('cannot call the app or CLI API with the cookie', function (string $uri) {
    ['session' => $session] = embedWorld();

    actingAsEmbed($session);
    $response = $this->getJson($uri, ['X-Yak-Protocol' => '1'])->assertUnauthorized();

    expect($response->headers->getCookies())->toBeEmpty();
})->with(['/api/app/v1/me', '/api/app/v1/threads', '/api/cli/v1/me']);

it('never lets a web cookie session through the embed page', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);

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

it('sends no-store and same-origin referrer', function () {
    ['thread' => $thread, 'session' => $session] = embedWorld();

    actingAsEmbed($session);
    $response = $this->get('/app/embed/threads/' . $thread->public_id)->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Referrer-Policy'))->toBe('same-origin');
});

it('keeps the allow-list names real', function () {
    $names = collect(Route::getRoutes()->getRoutes())->map->getName()->filter()->all();

    expect(array_values(array_diff(AppEmbedRoutes::ALLOWED, $names)))->toBe([]);
});

it('blocks the sending of messages and the settings pages', function (string $method, string $uri) {
    ['thread' => $thread, 'session' => $session] = embedWorld();

    actingAsEmbed($session);
    $this->call($method, str_replace('{thread}', $thread->public_id, $uri))->assertNotFound();
})->with([
    ['POST', '/threads/{thread}/messages'],
    ['GET', '/threads/{thread}'],
    ['GET', '/settings/devices'],
    ['GET', '/login'],
    ['GET', '/auth/google'],
]);

it('lets a new hand-off replace a live embed session', function () {
    ['device' => $device, 'session' => $session] = embedWorld();
    $headers = phoneHeadersFor($device->user);
    $code = mintEmbedCode($headers);

    actingAsEmbed($session);
    $this->withHeader('User-Agent', EMBED_USER_AGENT)->post('http://localhost/app/embed/session', ['code' => $code])->assertStatus(303);
});

it('a normal web session still reaches settings', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('settings.devices'))->assertOk();
    $this->actingAs($user)->get('/threads/' . Thread::factory()->create(['created_by_user_id' => $user->id])->public_id)->assertOk();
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

    expect($embed->json())->toBe($web->json())->and(AppEmbedRoutes::ALLOWED)->toContain('threads.agents.log')
        ->and(AppEmbedRoutes::ALLOWED)->not->toContain('threads.agents.stop', 'threads.agents.stop-all', 'threads.agents.messages.store');
});

it('answers 404 to an embed session for the log of an agent of another thread', function () {
    ['thread' => $thread, 'session' => $session] = embedWorld();
    $other = Thread::factory()->create(['created_by_user_id' => $thread->created_by_user_id]);
    $agent = ThreadAgent::factory()->create(['thread_id' => $other->id, 'task_id' => 'aother']);

    actingAsEmbed($session);
    $this->getJson("/threads/{$thread->public_id}/agents/{$agent->task_id}/log")->assertNotFound();
});

it('answers 404 to an embed session for the log of an agent of a hidden thread', function () {
    ['session' => $session] = embedWorld();
    $hidden = privateThreadOf(User::factory()->create());
    $agent = ThreadAgent::factory()->create(['thread_id' => $hidden->id, 'task_id' => 'ahidden']);

    actingAsEmbed($session);
    $this->getJson("/threads/{$hidden->public_id}/agents/{$agent->task_id}/log")->assertNotFound();
});

it('keeps stopping agents closed to an embed session', function (string $method, string $uri) {
    ['thread' => $thread, 'session' => $session] = embedWorld();
    $agent = ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_id' => 'aone']);

    actingAsEmbed($session);
    $this->call($method, str_replace(['{thread}', '{agent}'], [$thread->public_id, $agent->task_id], $uri))->assertNotFound();

    expect($agent->refresh()->stop_requested_at)->toBeNull();
})->with([
    ['POST', '/threads/{thread}/agents/stop'],
    ['POST', '/threads/{thread}/agents/{agent}/stop'],
]);

it('lets the phone press the buttons of the recording card', function (string $route) {
    ['thread' => $thread, 'session' => $session] = embedWorld();

    actingAsEmbed($session);
    $this->post(route($route, $thread, false))->assertRedirect();
})->with(['threads.stop', 'threads.walkthrough.skip-filming']);
