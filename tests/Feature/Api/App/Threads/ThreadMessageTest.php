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

const APP_MESSAGE_KEY = '0b9c3e0e-6d5c-4d7e-9b7a-2f5d1c6a9e11';

/** @return array{0: Thread, 1: User} */
function appIdleThread(): array
{
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$thread] = threadWithTask();
    $user = User::factory()->create(['name' => 'Test person']);
    $thread->forceFill(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id])->save();

    return [$thread, $user];
}

/** @return array{0: Thread, 1: User} */
function appRunningThread(): array
{
    [$thread] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $user = User::factory()->create(['name' => 'Test person']);
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet', 'created_by_user_id' => $user->id, 'owner_user_id' => $user->id])->save();

    return [$thread, $user];
}

it('stores the effort chosen with a steering message and refuses an unknown one', function () {
    [$thread, $user] = appRunningThread();
    fakeTurnCollaborators()['commands']->shouldReceive('setEffort', 'steer');
    $headers = phoneHeadersFor($user);

    $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Think harder', 'model' => 'sonnet', 'effort' => 'high', 'send_key' => APP_MESSAGE_KEY], $headers)->assertOk();
    $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Bad', 'effort' => 'extreme', 'send_key' => '0b9c3e0e-6d5c-4d7e-9b7a-2f5d1c6a9e12'], $headers)->assertUnprocessable();

    expect($thread->fresh()->effort)->toBe('high');
});

it('starts a turn with the sent file and returns the message uuid', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    [$thread, $user] = appIdleThread();

    $response = $this->post(appThreadPath($thread, '/messages'), [
        'message' => 'Retry the upload with backoff',
        'send_key' => APP_MESSAGE_KEY,
        'attachments' => [UploadedFile::fake()->image('shot.png')],
        'attachment_refs' => ['Image #1'],
    ], phoneHeadersFor($user) + ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'sent');

    $promptUuid = TaskRun::where('thread_id', $thread->id)->latest('id')->value('prompt_uuid');
    expect($response->json('uuid'))->toBe($promptUuid)
        ->and(ThreadTurnMessage::where('uuid', $promptUuid)->first()->attachments)->toHaveCount(1);
    ContractFixture::assertMatches('app', 'thread-message-sent', $response->json(), ['uuid']);
});

it('re-labels a sent file whose label the conversation already used', function () {
    [$thread, $user] = appIdleThread();
    TaskAttachment::factory()->for($thread->headTask(), 'task')->create(['reference' => 'Image #1']);

    $this->post(appThreadPath($thread, '/messages'), [
        'message' => 'Compare with [Image #1]',
        'send_key' => APP_MESSAGE_KEY,
        'attachments' => [UploadedFile::fake()->image('new.png')],
        'attachment_refs' => ['Image #1'],
    ], phoneHeadersFor($user) + ['Accept' => 'application/json'])->assertOk();

    $message = ThreadTurnMessage::query()->sole();

    expect($message->text)->toBe('Compare with [Image #2]')
        ->and($message->attachments->first()->reference)->toBe('Image #2');
});

it('queues after the turn when asked, once for a repeated send', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    [$thread, $user] = appRunningThread();
    $headers = phoneHeadersFor($user);
    $body = ['message' => 'Then update the docs', 'send_key' => APP_MESSAGE_KEY, 'delivery' => 'after_turn'];

    $first = $this->postJson(appThreadPath($thread, '/messages'), $body, $headers)->assertOk()->assertJsonPath('status', 'queued');
    $second = $this->postJson(appThreadPath($thread, '/messages'), $body, $headers)->assertOk();

    $pending = PendingSteeringMessage::where('text', 'Then update the docs')->sole();
    expect($first->json('uuid'))->toBe($pending->uuid)
        ->and($second->json())->toBe($first->json());
    $this->getJson(appThreadPath($thread), $headers)->assertOk()
        ->assertJsonFragment(['uuid' => $pending->uuid, 'state' => 'pending', 'mode' => 'queue', 'sendKey' => APP_MESSAGE_KEY]);
    ContractFixture::assertMatches('app', 'thread-message-queued', $first->json(), ['uuid']);
});

it('returns the new thread id for clear', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    [$thread, $user] = appIdleThread();
    app(ClaudeAccountResolver::class)->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(ClaudeAccount::factory()->system()->create(), 'sonnet'));

    $response = $this->postJson(appThreadPath($thread, '/messages'), ['message' => '/clear', 'send_key' => APP_MESSAGE_KEY], phoneHeadersFor($user))->assertOk();

    expect($response->json())->toHaveKeys(['status', 'uuid', 'threadId'])
        ->and($response->json('status'))->toBe('sent')
        ->and($response->json('uuid'))->toBeNull()
        ->and($response->json('threadId'))->toHaveLength(8);
    ContractFixture::assertMatches('app', 'thread-message-clear', $response->json(), ['threadId']);
});

it('answers each refusal of an idle thread with 409 and its code', function () {
    [$thread, $user] = appIdleThread();
    $headers = phoneHeadersFor($user);
    $send = fn () => $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Hello', 'send_key' => APP_MESSAGE_KEY], $headers)->assertStatus(409);

    $thread->forceFill(['status' => ThreadStatus::Closed])->save();
    $send()->assertJsonPath('error', 'thread_closed')->assertJsonPath('message', 'This thread is closed.');

    $thread->forceFill(['status' => ThreadStatus::Open, 'blocked_reason' => ThreadBlockReason::WaitingForRepository])->save();
    $send()->assertJsonPath('error', 'thread_blocked')->assertJsonPath('details.reason', 'waiting_for_repository');

    $thread->forceFill(['blocked_reason' => null, 'owner_side' => ThreadOwnerSide::Device])->save();
    $send()->assertJsonPath('error', 'thread_owned_by_device');
});

it('refuses an intent and a clear while a turn runs', function () {
    [$thread, $user] = appRunningThread();
    $headers = phoneHeadersFor($user);

    $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Fix it', 'send_key' => APP_MESSAGE_KEY, 'intent' => 'fix_preview'], $headers)
        ->assertStatus(409)->assertJsonPath('error', 'turn_running')->assertJsonPath('message', 'Yak is already working on this thread.');
    $this->postJson(appThreadPath($thread, '/messages'), ['message' => '/clear', 'send_key' => '4d1f3c0a-2b6e-4f3a-8a55-0c8f1a9b7d22'], $headers)
        ->assertStatus(409)->assertJsonPath('error', 'turn_running')->assertJsonPath('message', 'Stop the running turn before clearing.');
});

it('refuses a thread without tasks', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id]);

    $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Hello', 'send_key' => APP_MESSAGE_KEY], phoneHeadersFor($user))
        ->assertStatus(409)->assertJsonPath('error', 'thread_blocked')->assertJsonPath('details.reason', 'no_task');
});

it('leaves publishing a private thread to its owner, who has to acknowledge it', function () {
    $user = User::factory()->create(['name' => 'Test person']);
    $thread = privateThreadOf($user);
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($thread, $user, ThreadShareMode::People, [$recipient->id]);
    $body = ['message' => 'Record it', 'send_key' => APP_MESSAGE_KEY, 'intent' => 'record_walkthrough_and_open_pr'];

    $this->postJson(appThreadPath($thread, '/messages'), $body, phoneHeadersFor($user))
        ->assertStatus(422)->assertJsonStructure(['details' => ['errors' => ['acknowledged_private_publish']]]);
    $this->postJson(appThreadPath($thread, '/messages'), $body + ['acknowledged_private_publish' => true], phoneHeadersFor($recipient))
        ->assertStatus(409)->assertJsonPath('error', 'owner_publishes');

    expect($thread->fresh()->publish_acknowledged_at)->toBeNull();
});

it('asks a repeat that arrives during the send to try again, and sends once the lock is free', function () {
    [$thread, $user] = appIdleThread();
    $headers = phoneHeadersFor($user);
    $body = ['message' => 'Hello', 'send_key' => APP_MESSAGE_KEY];
    $this->app->bind(SendKeys::class, fn () => new SendKeys(lockWaitSeconds: 0));
    $lock = Cache::lock("thread-send-result:{$thread->id}:{$user->id}:" . APP_MESSAGE_KEY . ':lock', 30);
    expect($lock->get())->toBeTrue();

    $this->postJson(appThreadPath($thread, '/messages'), $body, $headers)->assertStatus(503)
        ->assertJsonPath('error', 'unavailable')
        ->assertJsonPath('message', 'Yak is still handling this request. Try again in a moment.');

    $lock->release();
    $this->postJson(appThreadPath($thread, '/messages'), $body, $headers)->assertOk();
    expect(ThreadTurnMessage::count())->toBe(1);
});

it('refuses a message that is not valid and names the field', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id]);
    $headers = phoneHeadersFor($user);
    $valid = ['message' => 'Hello', 'send_key' => APP_MESSAGE_KEY];

    $cases = [
        [['message' => 'Hello'], 'send_key'],
        [['send_key' => 'nope'] + $valid, 'send_key'],
        [['delivery' => 'later'] + $valid, 'delivery'],
        [['message' => ''] + $valid, 'message'],
        [['message' => str_repeat('a', 20001)] + $valid, 'message'],
        [['attachment_refs' => array_map(fn (int $i): string => "Image #{$i}", range(1, 9))] + $valid, 'attachment_refs'],
    ];

    foreach ($cases as [$body, $field]) {
        $this->postJson(appThreadPath($thread, '/messages'), $body, $headers)->assertStatus(422)->assertJsonStructure(['details' => ['errors' => [$field]]]);
    }
});

it('lets a share recipient send', function () {
    [$thread, $owner] = appRunningThread();
    fakeTurnCollaborators()['commands']->shouldReceive('steer');
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$recipient->id]);

    $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Hello', 'send_key' => APP_MESSAGE_KEY], phoneHeadersFor($recipient))->assertSuccessful();
});

it('keeps a waiting message without a stored pause after a stop, and runs it after the next turn', function () {
    [$thread, $user] = appIdleThread();
    app(ThreadCommands::class)->shouldReceive('interrupt', 'steer', 'setEffort');
    $headers = phoneHeadersFor($user);
    $send = fn (string $text, string $delivery = 'steer') => $this->postJson(appThreadPath($thread, '/messages'), ['message' => $text, 'send_key' => (string) Str::uuid(), 'delivery' => $delivery], $headers)->assertOk()->json('status');
    $releaseLock = fn () => Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null]);

    expect($send('Add the export'))->toBe('sent')
        ->and($send('Then update the docs', 'after_turn'))->toBe('queued');

    $this->postJson(appThreadPath($thread, '/stop'), [], $headers)->assertOk();

    expect($thread->refresh()->only(['queue_paused_reason', 'queue_paused_by_user_id', 'queue_paused_at']))->toBe(['queue_paused_reason' => null, 'queue_paused_by_user_id' => null, 'queue_paused_at' => null]);

    $releaseLock();
    expect($send('Fix the header'))->toBe('sent');

    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    $releaseLock();
    $next = app(QueuedMessageRunner::class)->afterTurn($run);

    expect($next)->not->toBeNull()
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(0)
        ->and(ThreadTurnMessage::query()->where('task_run_id', $next->id)->where('text', 'Then update the docs')->exists())->toBeTrue();
});

it('queues a writer\'s message behind a held step and refuses a person who may not answer it', function () {
    [$thread, $user] = appRunningThread();
    $repository = Repository::factory()->create();
    $thread->forceFill(['repo' => $repository->slug])->save();
    $user->forceFill(['github_id' => 901])->save();
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $user), 'write');
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);

    $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Run it', 'send_key' => '4d1f3c0a-2b6e-4f3a-8a55-0c8f1a9b7d22'], phoneHeadersFor(User::factory()->create()))
        ->assertStatus(409)->assertJsonPath('error', 'hold_open');
    expect(PendingSteeringMessage::count())->toBe(0);

    $this->postJson(appThreadPath($thread, '/messages'), ['message' => 'Go on with the tests', 'send_key' => APP_MESSAGE_KEY], phoneHeadersFor($user))->assertOk();

    expect($hold->refresh()->answer)->toBeNull()
        ->and(PendingSteeringMessage::query()->sole())->text->toBe('Go on with the tests')->answers_hold_ids->toBeNull();
});
