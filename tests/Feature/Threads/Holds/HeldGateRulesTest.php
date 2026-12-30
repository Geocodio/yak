<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\StepHoldAnswer;
use App\Exceptions\ThreadActionRefused;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/HoldHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

const HOLD_REWRITE_REPLY = '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01';

beforeEach(function () {
    freezeTestClock();
    Queue::fake();
});

/** @param  list<string>  $shown */
function holdRewriteTyped(string $text, array $shown = [], string $source = ThreadMessageInput::FROM_PERSON): ThreadMessageInput
{
    return new ThreadMessageInput($text, null, null, null, MessageDelivery::Steer, null, shownHoldIds: $shown, source: $source);
}

it('keeps the gate closed until the bound reply reached Claude, and lets only that message through', function () {
    $thread = Thread::factory()->create();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);
    $other = '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a02';

    expect(StepHold::gateClosedFor($thread->id, HOLD_REWRITE_REPLY))->toBeTrue()
        ->and(StepHold::gateClosedFor(null))->toBeFalse();

    // An answered step whose reply has no bound message keeps the gate closed for everything.
    $hold->forceFill(['answer' => StepHoldAnswer::AllowOnce, 'answered_at' => now()])->save();
    expect(StepHold::gateClosedFor($thread->id, HOLD_REWRITE_REPLY))->toBeTrue();

    $hold->forceFill(['reply_message_uuid' => HOLD_REWRITE_REPLY])->save();
    expect(StepHold::gateClosedFor($thread->id))->toBeTrue()
        ->and(StepHold::gateClosedFor($thread->id, $other))->toBeTrue()
        ->and(StepHold::gateClosedFor($thread->id, HOLD_REWRITE_REPLY))->toBeFalse();

    StepHold::markSentBy($other);
    expect(StepHold::gateClosedFor($thread->id))->toBeTrue();

    StepHold::markSentBy(HOLD_REWRITE_REPLY);
    expect(StepHold::gateClosedFor($thread->id))->toBeFalse();
});

it('keeps the gate open after a step that ended or that nobody could answer', function (StepHoldAnswer $answer) {
    $hold = StepHold::factory()->create(['answer' => $answer, 'answered_at' => now()]);

    expect(StepHold::gateClosedFor($hold->thread_id))->toBeFalse();
})->with([StepHoldAnswer::Ended, StepHoldAnswer::Skipped]);

it('ends only the open steps of a lost session, and with a reset also the answers still on the way', function () {
    $open = StepHold::factory()->create();
    $answered = ['thread_id' => $open->thread_id, 'answer' => StepHoldAnswer::AllowOnce, 'answered_at' => now(), 'reply_message_uuid' => HOLD_REWRITE_REPLY];
    $unsent = StepHold::factory()->create($answered);
    $sent = StepHold::factory()->create([...$answered, 'reply_sent_at' => now()]);
    $elsewhere = StepHold::factory()->create();

    expect(app(StepHolds::class)->endFor($open->thread))->toBe(1)
        ->and($unsent->refresh()->answer)->toBe(StepHoldAnswer::AllowOnce);

    expect(app(StepHolds::class)->endFor($open->thread, endsUnsent: true))->toBe(1)
        ->and($unsent->refresh()->answer)->toBe(StepHoldAnswer::Ended)
        ->and($sent->refresh()->answer)->toBe(StepHoldAnswer::AllowOnce)
        ->and($open->refresh()->answer)->toBe(StepHoldAnswer::Ended)
        ->and($elsewhere->refresh()->answer)->toBeNull();
});

it('never opens a step again once its reply reached Claude', function () {
    $hold = StepHold::factory()->create(['answer' => StepHoldAnswer::AllowOnce, 'answered_at' => now(), 'reply_message_uuid' => HOLD_REWRITE_REPLY, 'reply_sent_at' => now()]);
    $holds = app(StepHolds::class);

    $holds->reopen($hold->thread, [$hold->id]);
    $holds->reopenBoundTo($hold->thread_id, HOLD_REWRITE_REPLY);

    expect($hold->refresh()->answer)->toBe(StepHoldAnswer::AllowOnce);
});

it('closes nothing by a typed reply when a step opened that the person was not shown', function () {
    $shown = StepHold::factory()->create();
    $later = StepHold::factory()->create(['thread_id' => $shown->thread_id]);

    expect(app(StepHolds::class)->closeOpen($shown->thread, StepHoldAnswer::Replied, null, HOLD_REWRITE_REPLY, [$shown->public_id]))->toBe([])
        ->and($shown->refresh()->answer)->toBeNull()
        ->and($later->refresh()->answer)->toBeNull()
        ->and(app(StepHolds::class)->closeOpen($shown->thread, StepHoldAnswer::Replied, null, HOLD_REWRITE_REPLY, [$shown->public_id, $later->public_id]))->toEqualCanonicalizing([$shown->id, $later->id]);
});

it('refuses a message from a person who may not answer while a step is held, also one that names the step', function () {
    [$thread] = holdWorld();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);
    $sam = User::factory()->create(['github_id' => 502]);
    RemoteRead::put(GitHubWriteAccess::readKey(Repository::query()->where('slug', $thread->repo)->sole(), $sam), 'read');

    expect(fn () => app(ThreadMessageSender::class)->send($thread, $sam, holdRewriteTyped('Yes, go ahead', [$hold->public_id])))->toThrow(ThreadActionRefused::class, 'Waits for Dana')
        ->and($hold->refresh()->answer)->toBeNull();
});

it('refuses Claude in another thread a /clear while a step is held', function () {
    [$thread, $dana] = holdWorld();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);

    expect(fn () => app(ThreadMessageSender::class)->send($thread, $dana, holdRewriteTyped('/clear', source: 'agent')))->toThrow(ThreadActionRefused::class, 'Answer the held step first.')
        ->and($hold->refresh()->answer)->toBeNull();
});

it('takes the typed reply of a writer who was shown every step as their answer', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldIgnoreMissing();
    [$thread, $task] = threadWithTask();
    [, $dana] = holdWorld();
    $thread->forceFill(['repo' => Repository::query()->latest('id')->first()->slug, 'owner_user_id' => $dana->id])->save();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);

    $result = app(ThreadMessageSender::class)->send($thread, $dana, holdRewriteTyped('Yes, go ahead', [$hold->public_id]));

    expect($hold->refresh())->answer->toBe(StepHoldAnswer::Replied)
        ->answered_by_user_id->toBe($dana->id)
        ->reply_message_uuid->toBe($result->uuid);
});

it('lets a taken-back allowance pass only from a person who may answer, under its own intent', function (string $case, bool $passes) {
    [$thread, $dana] = holdWorld();
    $author = $case === 'stranger' ? User::factory()->create() : $dana;

    expect(HoldAnswerers::narrowsPermission($thread, $case === 'other intent' ? 'held_step' : 'allowed_list', $case === 'nobody' ? null : $author->id))->toBe($passes);
})->with([
    'a writer' => ['writer', true],
    'a person without access' => ['stranger', false],
    'no author' => ['nobody', false],
    'another intent' => ['other intent', false],
]);

it('keeps no answer without an author', function () {
    $hold = StepHold::factory()->create(['answer' => StepHoldAnswer::AllowOnce, 'answered_at' => now(), 'reply_message_uuid' => HOLD_REWRITE_REPLY]);

    expect(HoldAnswerers::keepsAnswer($hold->thread, HOLD_REWRITE_REPLY, null))->toBeFalse()
        ->and($hold->refresh()->answer)->toBeNull();
});
