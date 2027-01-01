<?php

use App\Enums\TaskStatus;
use App\Events\TurnCompleted;
use App\Jobs\Push\SendApnsAlertJob;
use App\Models\ClaudeAccount;
use App\Models\DevicePushToken;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\AccountProblemPush;
use App\Services\Push\PullRequestPush;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPresence;
use App\Services\Push\ThreadPush;
use App\Services\Threads\NeedsYouCount;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Support\ContractFixture;
use Tests\Support\FakePushEndpoint;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16 12:00:00', 'UTC'));
    $this->user = User::factory()->create(['name' => 'Test person']);
    $this->thread = Thread::factory()->create(['title' => 'Retry failed uploads', 'public_id' => 'd0e515ef', 'owner_user_id' => $this->user->id]);
    $this->token = alertTokenFor($this->user);
});

function alertBody(int $index = 0): array
{
    return json_decode(apnsRequests('/3/device/')[$index]->body(), true);
}

function sendTurnFinishedPush(Thread $thread, User $user): int
{
    return app(ThreadPush::class)->send(PushEvent::TurnFinished, $thread, [$user], 'Done', 'run-7');
}

it('alerts a phone that a question needs the person, with the badge and a hashed collapse id', function () {
    fakeApns();
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'status' => TaskStatus::AwaitingClarification, 'started_by_user_id' => $this->user->id]);
    $send = fn (?string $card = null) => app(ThreadPush::class)->send(PushEvent::NeedsYou, $this->thread, [$this->user], 'Yak has a question for you.', "thread-{$this->thread->id}-clarification", $card);

    expect($send())->toBe(1)
        ->and(apnsRequests('/3/device/' . str_repeat('a1', 32)))->toHaveCount(1);
    $send('card-question');

    $body = alertBody();
    expect($body['aps']['badge'])->toBe(NeedsYouCount::for($this->user))
        ->and($body['yak']['needsYouCount'])->toBe($body['aps']['badge'])
        ->and($body['aps']['interruption-level'])->toBe('time-sensitive')
        ->and(apnsRequests('/3/device/')[0]->header('apns-collapse-id')[0])->toMatch('/^[0-9a-f]{32}$/');
    ContractFixture::assertMatches('app', 'push/alert-needs-you', $body);
    ContractFixture::assertMatches('app', 'push/alert-needs-you-question', alertBody(1));
});

it('alerts a finished turn as active', function () {
    fakeApns();
    $this->thread->delete();
    [, $run, $thread] = endedTurn();
    $thread->update(['title' => 'Retry failed uploads', 'public_id' => 'd0e515ef']);
    $run->update(['driver_user_id' => $this->user->id]);

    event(new TurnCompleted($run->fresh()));

    expect(alertBody()['aps']['interruption-level'])->toBe('active')
        ->and(alertBody()['yak']['event'])->toBe('turn_finished');
    ContractFixture::assertMatches('app', 'push/alert-turn-finished', alertBody());
});

it('alerts an opened pull request', function () {
    fakeApns();

    app(PullRequestPush::class)->opened(YakTask::factory()->create(['thread_id' => $this->thread->id]));

    expect(alertBody()['aps']['alert']['body'])->toBe('Yak opened a pull request.');
    ContractFixture::assertMatches('app', 'push/alert-pull-request', alertBody());
});

it('keeps the title and body of a thread that read a sensitive connection out of the alert', function () {
    fakeApns();
    $this->thread->delete();
    $thread = readsSensitiveConnection(Thread::factory()->private($this->user)->create(['title' => 'Secret migration plan', 'public_id' => 'd0e515ef']));

    app(ThreadPush::class)->send(PushEvent::NeedsYou, $thread, [$this->user], 'Secret body text');

    expect(alertBody()['aps']['alert'])->toBe(['title' => 'Private thread', 'body' => 'Open Yak to read it.'])
        ->and(apnsRequests('/3/device/')[0]->body())->not->toContain('Secret');
    ContractFixture::assertMatches('app', 'push/alert-private', alertBody());
});

it('alerts an account problem without a thread', function () {
    fakeApns();
    $account = ClaudeAccount::factory()->create(['name' => 'Team account', 'owner_user_id' => $this->user->id]);

    app(AccountProblemPush::class)->send($account, 'Team account hit its usage limit.');

    $body = alertBody();
    expect($body['yak']['kind'])->toBe('account')
        ->and($body['yak']['id'])->toBeNull()
        ->and($body['aps']['thread-id'])->toBe('account');
    ContractFixture::assertMatches('app', 'push/alert-account', $body);
});

it('sends to the browser and the phone, and only to the browser without a key', function () {
    fakeApns();
    $web = FakePushEndpoint::install();
    $device = $web->subscription($this->user);
    $web->respondWith()->respondWith();

    expect(sendTurnFinishedPush($this->thread, $this->user))->toBe(1)
        ->and(apnsRequests('/3/device/'))->toHaveCount(1);
    $web->assertSentTo($device->endpoint);
    expect($web->requests())->toHaveCount(1);

    config(['yak.apns.key_path' => '']);
    $phoneOnly = User::factory()->create();
    alertTokenFor($phoneOnly, str_repeat('b2', 32));

    expect(sendTurnFinishedPush($this->thread, $this->user))->toBe(1)
        ->and(sendTurnFinishedPush($this->thread, $phoneOnly))->toBe(0)
        ->and(apnsRequests('/3/device/'))->toHaveCount(1)
        ->and($web->requests())->toHaveCount(2);
});

it('sends nothing when the event is off, the thread is open or the phone is revoked', function () {
    fakeApns();

    $this->user->setPushPreferences(['turn_finished' => false]);
    expect(sendTurnFinishedPush($this->thread, $this->user))->toBe(0);

    $this->user->setPushPreferences(['turn_finished' => true]);
    $this->token->device->forceFill(['revoked_at' => now()])->save();
    expect(sendTurnFinishedPush($this->thread, $this->user))->toBe(0);

    alertTokenFor($this->user, str_repeat('b2', 32));
    $this->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnTrue();
    expect(sendTurnFinishedPush($this->thread, $this->user))->toBe(0)
        ->and(apnsRequests('/3/device/'))->toBeEmpty();
});

it('sends the alert only after the transaction commits', function () {
    fakeApns();

    DB::transaction(function () {
        sendTurnFinishedPush($this->thread, $this->user);
        expect(apnsRequests('/3/device/'))->toBeEmpty();
    });

    expect(apnsRequests('/3/device/'))->toHaveCount(1);
});

it('sends no queued alert to a phone revoked in the meantime', function () {
    fakeApns();
    $this->token->device->forceFill(['revoked_at' => now()])->save();

    app()->call([new SendApnsAlertJob($this->token->id, []), 'handle']);

    expect(apnsRequests('/3/device/'))->toBeEmpty();
});

it('deletes a token Apple no longer knows and stores any other refusal', function () {
    Exceptions::fake();
    fakeApns(['api.push.apple.com/*' => Http::sequence()->push(['reason' => 'PayloadTooLarge'], 400)->push(['reason' => 'Unregistered'], 410)]);

    sendTurnFinishedPush($this->thread, $this->user);
    expect($this->token->fresh()->last_error)->toBe('400 PayloadTooLarge');
    Exceptions::assertReportedCount(1);

    sendTurnFinishedPush($this->thread, $this->user);
    expect(DevicePushToken::count())->toBe(0)
        ->and(apnsRequests('/3/device/'))->toHaveCount(2);
});

it('retries a timeout and a 5xx twice', function (Closure $answer, string $expectedError, int $recordedRequests) {
    Exceptions::fake();
    fakeApns(['api.push.apple.com/*' => $answer]);
    $push = ['title' => 'T', 'body' => 'B', 'url' => '/threads/d0e515ef', 'tag' => 'run-1', 'event' => 'turn_finished', 'kind' => 'thread', 'id' => 'd0e515ef'];
    $attempt = function (int $number) use ($push): SendApnsAlertJob {
        $job = (new SendApnsAlertJob($this->token->id, $push))->withFakeQueueInteractions();
        $job->job->attempts = $number;
        app()->call([$job, 'handle']);

        return $job;
    };

    $attempt(1)->assertReleased(5);
    $attempt(2)->assertReleased(30);
    expect($this->token->fresh()->last_error)->toBeNull();

    $attempt(3)->assertNotReleased();
    expect($this->token->fresh()->last_error)->toBe($expectedError)
        ->and(apnsRequests('/3/device/'))->toHaveCount($recordedRequests);
})->with([
    'a 5xx' => [fn () => Http::response(['reason' => 'InternalServerError'], 500), '500 InternalServerError', 3],
    'a timeout' => [fn () => throw new ConnectionException('timed out'), '0 ConnectionException', 0],
]);
