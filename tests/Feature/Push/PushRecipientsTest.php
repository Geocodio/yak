<?php

use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Push\PushRecipients;

/** @return list<int> */
function recipientIds(array $users): array
{
    return array_map(fn (User $user): int => $user->id, $users);
}

function recipientRun(Thread $thread, ?User $driver): TaskRun
{
    return TaskRun::factory()->create(['thread_id' => $thread->id, 'driver_user_id' => $driver?->id]);
}

function recipientSteer(TaskRun $run, ?User $author): void
{
    ThreadTurnMessage::factory()->steer()->create([
        'task_run_id' => $run->id,
        'author_user_id' => $author?->id,
        'author_name' => $author->name ?? 'Yak',
        'source' => $author === null ? 'system' : 'web',
    ]);
}

it('addresses a turn to its driver, then the people who steered it in their order, each once, in one query', function () {
    [$driver, $first, $second] = User::factory()->count(3)->create();
    $run = recipientRun(Thread::factory()->create(), $driver);
    foreach ([$second, null, $first, $second, $driver] as $author) {
        recipientSteer($run, $author);
    }

    DB::enableQueryLog();
    $recipients = app(PushRecipients::class)->forTurn($run);

    expect(recipientIds($recipients))->toBe([$driver->id, $second->id, $first->id])
        ->and(collect(DB::getQueryLog())->filter(fn (array $entry): bool => str_contains($entry['query'], 'thread_turn_messages')))->toHaveCount(1);
});

it('addresses a turn without a driver to its steerers, and to nobody without any', function () {
    $run = recipientRun(Thread::factory()->create(), null);
    expect(app(PushRecipients::class)->forTurn($run))->toBe([]);

    $steerer = User::factory()->create();
    recipientSteer($run, $steerer);

    expect(recipientIds(app(PushRecipients::class)->forTurn($run)))->toBe([$steerer->id]);
});

it('addresses a blocked thread to its latest driver and its owner, each once', function () {
    [$owner, $driver] = User::factory()->count(2)->create();
    $thread = Thread::factory()->create(['owner_user_id' => $owner->id]);
    recipientRun($thread, $owner);
    recipientRun($thread, $driver);
    $solo = Thread::factory()->create(['owner_user_id' => $owner->id]);
    recipientRun($solo, $owner);

    expect(recipientIds(app(PushRecipients::class)->forBlockedThread($thread)))->toEqualCanonicalizing([$owner->id, $driver->id])
        ->and(recipientIds(app(PushRecipients::class)->forBlockedThread($solo)))->toBe([$owner->id]);
});

it('addresses a clarification question to the latest driver', function () {
    [$earlier, $driver] = User::factory()->count(2)->create();
    $thread = Thread::factory()->create(['owner_user_id' => $earlier->id]);
    recipientRun($thread, $earlier);
    recipientRun($thread, $driver);

    expect(recipientIds(app(PushRecipients::class)->forClarification($thread)))->toBe([$driver->id]);
});

it('addresses held events, pull requests and stacks to the owner, and an ownerless stack to nobody', function () {
    $owner = User::factory()->create();
    $root = Thread::factory()->private($owner)->create();
    $child = Thread::factory()->child($root)->create();
    $recipients = app(PushRecipients::class);

    expect(recipientIds($recipients->forHeldEvent($child)))->toBe([$owner->id])
        ->and(recipientIds($recipients->forPullRequest($child)))->toBe([$owner->id])
        ->and(recipientIds($recipients->forStack($child)))->toBe([$owner->id])
        ->and($recipients->forStack(Thread::factory()->create()))->toBe([]);
});

it('escalates a child question to the driver of the parent, else to the root owner', function () {
    [$owner, $driver] = User::factory()->count(2)->create();
    $root = Thread::factory()->private($owner)->create();
    $child = Thread::factory()->child($root)->create();

    expect(recipientIds(app(PushRecipients::class)->forChildEscalation($child)))->toBe([$owner->id]);

    recipientRun($root, $driver);

    expect(recipientIds(app(PushRecipients::class)->forChildEscalation($child->fresh())))->toBe([$driver->id]);
});
