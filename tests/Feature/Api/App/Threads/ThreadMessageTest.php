<?php

use App\DataTransferObjects\ResolvedAccount;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\SendKeys;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadSharing;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Support\ContractFixture;

require_once __DIR__ . '/../../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../../Support/ThreadTurnsHelpers.php';

const APP_SEND_KEY = '0b9c3e0e-6d5c-4d7e-9b7a-2f5d1c6a9e11';

/** @return array{0: Thread, 1: User} */
function idleThreadForApp(): array
{
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$thread] = threadWithTask();
    $user = User::factory()->create(['name' => 'Test person']);
    $thread->forceFill(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id])->save();

    return [$thread, $user];
}

/** @return array{0: Thread, 1: User} */
function runningThreadForApp(): array
{
    [$thread] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $user = User::factory()->create(['name' => 'Test person']);
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet', 'created_by_user_id' => $user->id, 'owner_user_id' => $user->id])->save();

    return [$thread, $user];
}

it('stores the effort chosen with a steering message', function () {
    [$thread, $user] = runningThreadForApp();
    fakeTurnCollaborators()['commands']->shouldReceive('setEffort', 'steer');

    $this->post(appThreadPath($thread, '/messages'), ['message' => 'Think harder', 'model' => 'sonnet', 'effort' => 'high', 'send_key' => APP_SEND_KEY], phoneHeadersFor($user) + ['Accept' => 'application/json'])->assertOk();
    $this->post(appThreadPath($thread, '/messages'), ['message' => 'Bad', 'effort' => 'extreme', 'send_key' => '0b9c3e0e-6d5c-4d7e-9b7a-2f5d1c6a9e12'], phoneHeadersFor($user) + ['Accept' => 'application/json'])->assertUnprocessable();

    expect($thread->fresh()->effort)->toBe('high');
});

it('starts a turn and returns the message uuid', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    [$thread, $user] = idleThreadForApp();

    $response = $this->post(appThreadPath($thread, '/messages'), [
        'message' => 'Retry the upload with backoff',
        'send_key' => APP_SEND_KEY,
        'attachments' => [UploadedFile::fake()->image('shot.png')],
        'attachment_refs' => ['Image #1'],
    ], phoneHeadersFor($user) + ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'sent');

    $promptUuid = TaskRun::where('thread_id', $thread->id)->latest('id')->value('prompt_uuid');
    expect($response->json('uuid'))->toBe($promptUuid)
        ->and(ThreadTurnMessage::where('uuid', $promptUuid)->first()->attachments)->toHaveCount(1);
    ContractFixture::assertMatches('app', 'thread-message-sent', $response->json(), ['uuid']);
});

it('re-labels a sent file whose label the conversation already used', function () {
    [$thread, $user] = idleThreadForApp();
    TaskAttachment::factory()->for($thread->headTask(), 'task')->create(['reference' => 'Image #1']);

    $this->post(appThreadPath($thread, '/messages'), [
        'message' => 'Compare with [Image #1]',
        'send_key' => APP_SEND_KEY,
        'attachments' => [UploadedFile::fake()->image('new.png')],
        'attachment_refs' => ['Image #1'],
    ], phoneHeadersFor($user) + ['Accept' => 'application/json'])->assertOk();

    $message = ThreadTurnMessage::query()->sole();

    expect($message->text)->toBe('Compare with [Image #2]')
        ->and($message->attachments->first()->reference)->toBe('Image #2');
});

it('queues after the turn when asked', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    [$thread, $user] = runningThreadForApp();
    $headers = phoneHeadersFor($user);

    $response = $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Then update the docs', 'send_key' => APP_SEND_KEY, 'delivery' => 'after_turn'], $headers)
        ->assertOk()->assertJsonPath('status', 'queued');

    $pending = PendingSteeringMessage::where('text', 'Then update the docs')->firstOrFail();
    expect($response->json('uuid'))->toBe($pending->uuid);
    $this->getJson(appThreadPath($thread), $headers)->assertOk()
        ->assertJsonFragment(['uuid' => $pending->uuid, 'state' => 'pending', 'mode' => 'queue', 'sendKey' => APP_SEND_KEY]);
    ContractFixture::assertMatches('app', 'thread-message-queued', $response->json(), ['uuid']);
});

it('returns the new thread id for clear', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    [$thread, $user] = idleThreadForApp();
    app(ClaudeAccountResolver::class)->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(ClaudeAccount::factory()->system()->create(), 'sonnet'));

    $response = $this->postJson(appThreadPath($thread, '/messages'), ['message' => '/clear', 'send_key' => APP_SEND_KEY], phoneHeadersFor($user))->assertOk();

    expect($response->json())->toHaveKeys(['status', 'uuid', 'threadId'])
        ->and($response->json('status'))->toBe('sent')
        ->and($response->json('uuid'))->toBeNull()
        ->and($response->json('threadId'))->toHaveLength(8);
    ContractFixture::assertMatches('app', 'thread-message-clear', $response->json(), ['threadId']);
});

it('repeats safely over HTTP', function () {
    [$thread, $user] = runningThreadForApp();
    $headers = phoneHeadersFor($user);
    $body = ['message' => 'Then update the docs', 'send_key' => APP_SEND_KEY, 'delivery' => 'after_turn'];

    $first = $this->postJson(appThreadPath($thread, '/messages'), $body, $headers)->assertOk()->json();
    $second = $this->postJson(appThreadPath($thread, '/messages'), $body, $headers)->assertOk()->json();

    expect($second)->toBe($first)
        ->and(PendingSteeringMessage::where('text', 'Then update the docs')->count())->toBe(1);
});

it('answers each refusal with 409 and its code', function () {
    [$thread, $user] = idleThreadForApp();
    $headers = phoneHeadersFor($user);
    $body = ['message' => 'Hello', 'send_key' => APP_SEND_KEY];

    $thread->forceFill(['status' => ThreadStatus::Closed])->save();
    $this->postJson(appThreadPath($thread, '/messages'), $body, $headers)->assertStatus(409)->assertJsonPath('error', 'thread_closed')->assertJsonPath('message', 'This thread is closed.');

    $thread->forceFill(['status' => ThreadStatus::Open, 'blocked_reason' => ThreadBlockReason::WaitingForRepository])->save();
    $this->postJson(appThreadPath($thread, '/messages'), $body, $headers)->assertStatus(409)
        ->assertJsonPath('error', 'thread_blocked')
        ->assertJsonPath('details.reason', 'waiting_for_repository');

    $thread->forceFill(['blocked_reason' => null, 'owner_side' => ThreadOwnerSide::Device])->save();
    $this->postJson(appThreadPath($thread, '/messages'), $body, $headers)->assertStatus(409)->assertJsonPath('error', 'thread_owned_by_device');
});

it('refuses an intent and a clear while a turn runs', function () {
    [$thread, $user] = runningThreadForApp();
    $headers = phoneHeadersFor($user);

    $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Fix it', 'send_key' => APP_SEND_KEY, 'intent' => 'fix_preview'], $headers)
        ->assertStatus(409)->assertJsonPath('error', 'turn_running')->assertJsonPath('message', 'Yak is already working on this thread.');
    $this->postJson(appThreadPath($thread, '/messages'), ['message' => '/clear', 'send_key' => '4d1f3c0a-2b6e-4f3a-8a55-0c8f1a9b7d22'], $headers)
        ->assertStatus(409)->assertJsonPath('error', 'turn_running')->assertJsonPath('message', 'Stop the running turn before clearing.');
});

it('refuses a thread without tasks', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id]);

    $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Hello', 'send_key' => APP_SEND_KEY], phoneHeadersFor($user))
        ->assertStatus(409)->assertJsonPath('error', 'thread_blocked')->assertJsonPath('details.reason', 'no_task');
});

it('asks for the publish acknowledgement on a private thread', function () {
    $user = User::factory()->create();
    $thread = privateThreadOf($user);
    YakTask::factory()->create(['thread_id' => $thread->id]);

    $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Record it', 'send_key' => APP_SEND_KEY, 'intent' => 'record_walkthrough_and_open_pr'], phoneHeadersFor($user))
        ->assertStatus(422)->assertJsonStructure(['details' => ['errors' => ['acknowledged_private_publish']]]);
});

it('answers a repeat that arrives mid-send with a 503 sentence, then succeeds once the lock is free', function () {
    [$thread, $user] = idleThreadForApp();
    $headers = phoneHeadersFor($user);
    $body = ['message' => 'Hello', 'send_key' => APP_SEND_KEY];
    $this->app->bind(SendKeys::class, fn () => new SendKeys(lockWaitSeconds: 0));
    $lock = Cache::lock("thread-send-result:{$thread->id}:{$user->id}:" . APP_SEND_KEY . ':lock', 30);
    expect($lock->get())->toBeTrue();

    $this->postJson(appThreadPath($thread, '/messages'), $body, $headers)->assertStatus(503)
        ->assertJsonPath('error', 'unavailable')
        ->assertJsonPath('message', 'Yak is still handling this request. Try again in a moment.');

    $lock->release();
    $this->postJson(appThreadPath($thread, '/messages'), $body, $headers)->assertOk();
    expect(ThreadTurnMessage::count())->toBe(1);
});

it('validates the message', function (array $body, string $field) {
    [$thread, $user] = idleThreadForApp();

    $this->postJson(appThreadPath($thread, '/messages'), $body, phoneHeadersFor($user))
        ->assertStatus(422)->assertJsonStructure(['details' => ['errors' => [$field]]]);
})->with([
    'no send key' => [['message' => 'Hello'], 'send_key'],
    'bad send key' => [['message' => 'Hello', 'send_key' => 'nope'], 'send_key'],
    'bad delivery' => [['message' => 'Hello', 'send_key' => APP_SEND_KEY, 'delivery' => 'later'], 'delivery'],
    'empty message' => [['message' => '', 'send_key' => APP_SEND_KEY], 'message'],
    'too many refs' => [['message' => 'Hello', 'send_key' => APP_SEND_KEY, 'attachment_refs' => ['Image #1', 'Image #2', 'Image #3', 'Image #4', 'Image #5', 'Image #6', 'Image #7', 'Image #8', 'Image #9']], 'attachment_refs'],
    'long message' => [['message' => str_repeat('a', 20001), 'send_key' => APP_SEND_KEY], 'message'],
]);

it('lets a share recipient send', function () {
    [$thread, $owner] = runningThreadForApp();
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$recipient->id]);

    $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Hello', 'send_key' => APP_SEND_KEY], phoneHeadersFor($recipient))
        ->assertSuccessful();

    $this->getJson(appThreadPath($thread), phoneHeadersFor($recipient))->assertOk();
});

it('answers a hidden thread like a missing one', function () {
    $hidden = privateThreadOf(User::factory()->create());
    $headers = phoneHeadersFor(User::factory()->create());
    $body = ['message' => 'Hello', 'send_key' => APP_SEND_KEY];

    $missing = $this->postJson('/api/app/v1/threads/zzzzzzzz/messages', $body, $headers)->assertNotFound();
    $this->postJson(appThreadPath($hidden, '/messages'), $body, $headers)->assertNotFound()->assertExactJson($missing->json());
});

it('refuses without a token, with a revoked phone and with a computer token', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $body = ['message' => 'Hello', 'send_key' => APP_SEND_KEY];

    $this->postJson(appThreadPath($thread, '/messages'), $body, ['X-Yak-Protocol' => '1'])->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');

    [$device, $headers] = phoneWithHeaders(['user_id' => $user->id]);
    $device->update(['revoked_at' => now()]);
    $this->postJson(appThreadPath($thread, '/messages'), $body, $headers)->assertUnauthorized()->assertJsonPath('error', 'device_revoked');

    [, $computerHeaders] = phoneWithHeaders(['user_id' => $user->id], isPhone: false);
    $this->postJson(appThreadPath($thread, '/messages'), $body, $computerHeaders)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
});

it('keeps a phone user\'s waiting message without a stored pause after a stop, and runs it after their next turn', function () {
    [$thread, $user] = idleThreadForApp();
    app(ThreadCommands::class)->shouldReceive('interrupt', 'steer', 'setEffort');
    $headers = phoneHeadersFor($user);
    $send = fn (string $text, string $delivery = 'steer') => $this->postJson(appThreadPath($thread, '/messages'), ['message' => $text, 'send_key' => (string) Str::uuid(), 'delivery' => $delivery], $headers)->assertOk()->json('status');

    expect($send('Add the export'))->toBe('sent')
        ->and($send('Then update the docs', 'after_turn'))->toBe('queued');

    $this->postJson(appThreadPath($thread, '/stop'), [], $headers)->assertOk();

    expect($thread->refresh()->only(['queue_paused_reason', 'queue_paused_by_user_id', 'queue_paused_at']))->toBe(['queue_paused_reason' => null, 'queue_paused_by_user_id' => null, 'queue_paused_at' => null]);

    Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null]);
    expect($send('Fix the header'))->toBe('sent');

    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null]);
    $next = app(QueuedMessageRunner::class)->afterTurn($run);

    expect($next)->not->toBeNull()
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(0)
        ->and(ThreadTurnMessage::query()->where('task_run_id', $next->id)->where('text', 'Then update the docs')->exists())->toBeTrue();
});

it('queues a message of the apps behind a held step, because it can be written before the step was held', function () {
    [$thread, $user] = runningThreadForApp();
    $repository = Repository::factory()->create();
    $thread->forceFill(['repo' => $repository->slug])->save();
    $user->forceFill(['github_id' => 901])->save();
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $user), 'write');
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);

    $this->post(appThreadPath($thread, '/messages'), ['message' => 'Go on with the tests', 'send_key' => APP_SEND_KEY], phoneHeadersFor($user) + ['Accept' => 'application/json'])->assertOk();

    expect($hold->refresh()->answer)->toBeNull()
        ->and(PendingSteeringMessage::query()->sole())->text->toBe('Go on with the tests')->answers_hold_ids->toBeNull();
});
