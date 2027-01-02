<?php

use App\Enums\ThreadShareMode;
use App\Exceptions\ThreadActionRefused;
use App\Http\Middleware\ClientProtocol;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadSharing;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\Support\ContractFixture;

function appTestRoutes(Closure $routes): void
{
    Route::middleware(['web', 'client.protocol:app', 'auth.device:phone'])->withoutMiddleware(ClientProtocol::WITHOUT_WEB_STATE)->group($routes);
}

it('renders a refusal as 409 with its code, message and details', function () {
    appTestRoutes(function (): void {
        Route::post('/api/app/v1/test-refuse', fn () => throw ThreadActionRefused::because('thread_blocked', 'This thread has not started yet. It starts when its repository is set up.', ['reason' => 'waiting_for_repository']));
        Route::post('/api/app/v1/test-closed', fn () => throw ThreadActionRefused::because('thread_closed', 'This thread is closed.'));
    });
    [, $headers] = phoneWithHeaders();

    $response = $this->postJson('/api/app/v1/test-refuse', [], $headers)->assertStatus(409)
        ->assertExactJson(['error' => 'thread_blocked', 'message' => 'This thread has not started yet. It starts when its repository is set up.', 'details' => ['reason' => 'waiting_for_repository']]);
    ContractFixture::assertMatches('app', 'error-thread-blocked', $response->json());

    $this->postJson('/api/app/v1/test-closed', [], $headers)->assertStatus(409)->assertExactJson(['error' => 'thread_closed', 'message' => 'This thread is closed.']);
});

it('answers 404 for a hidden thread and lets the owner and a share recipient through on a drive route', function () {
    appTestRoutes(fn () => Route::post('/api/app/v1/test-drive/{thread}', fn (Thread $thread) => response()->json(['status' => 'ok']))->middleware('thread.drive'));
    $owner = User::factory()->create(['name' => 'Test person']);
    $thread = privateThreadOf($owner, ['public_id' => '12345678']);
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$recipient->id]);
    $path = '/api/app/v1/test-drive/12345678';

    $this->postJson($path, [], phoneHeadersFor(User::factory()->create()))->assertNotFound()->assertExactJson(['error' => 'not_found', 'message' => 'Not found.']);
    $this->postJson($path, [], phoneHeadersFor($recipient))->assertOk();
    $this->postJson($path, [], phoneHeadersFor($owner))->assertOk();
});

it('refuses a person who may see a thread but not drive it', function () {
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'drive' ? false : null);
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id]);
    $headers = phoneHeadersFor($owner);

    // One route that checks in its middleware and one that checks in its form request.
    $this->postJson(appThreadPath($thread, '/step-limit'), [], $headers)->assertForbidden();
    $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Hello', 'send_key' => '7f2c1d9e-3b4a-4c5d-8e6f-0a1b2c3d4e5f'], $headers)->assertForbidden();
});

it('binds threads by public id only on the app API, also one made of digits', function () {
    appTestRoutes(fn () => Route::get('/api/app/v1/test-thread/{thread}', fn (Thread $thread) => response()->json(['id' => $thread->public_id])));
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'public_id' => '12345678']);
    $headers = phoneHeadersFor($owner);

    $this->getJson("/api/app/v1/test-thread/{$thread->id}", $headers)->assertNotFound()->assertJsonPath('error', 'not_found');
    $this->getJson('/api/app/v1/test-thread/12345678', $headers)->assertOk()->assertJson(['id' => '12345678']);
});

it('names the newest task as head and the first one as the home of queued messages', function () {
    $thread = Thread::factory()->create();
    expect($thread->headTask())->toBeNull();

    $first = YakTask::factory()->create(['thread_id' => $thread->id]);
    $second = YakTask::factory()->create(['thread_id' => $thread->id]);

    expect($thread->headTask()->is($second))->toBeTrue()
        ->and($thread->messagesRootTask()->is($first->rootTask()))->toBeTrue();
});
