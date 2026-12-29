<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Exceptions\ThreadActionRefused;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Tasks\StoppedTaskReplies;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\SendKeys;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

require_once __DIR__ . '/Helpers.php';

beforeEach(function () {
    Queue::fake();
});

it('returns the first result for a repeated send key and sends once, also after the cache is gone', function (bool $isCacheGone) {
    [$thread, $user] = messageRewriteBusyThread();
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->once();
    $input = messageRewriteSendInput();

    $first = app(ThreadMessageSender::class)->send($thread, $user, $input);
    $isCacheGone && Cache::flush();
    $second = app(ThreadMessageSender::class)->send($thread, $user, $input);

    expect($second)->toEqual($first)
        ->and($first->status)->toBe('sent')
        ->and(PendingSteeringMessage::query()->where('send_key', MESSAGE_REWRITE_KEY)->count())->toBe(1);
})->with(['cached' => false, 'cache gone' => true]);

it('does not answer a second person with the first person\'s message or turn for the same send key', function (bool $isRunning) {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'steer');
    $thread = $isRunning ? messageRewriteBusyThread()[0] : threadWithTask()[0];
    [$first, $second] = User::factory()->count(2)->create();
    $input = messageRewriteSendInput('Do it');

    $firstResult = app(ThreadMessageSender::class)->send($thread, $first, $input);
    Cache::flush();
    $secondResult = app(ThreadMessageSender::class)->send($thread, $second, $input);

    expect($secondResult->uuid)->not->toBe($firstResult->uuid)
        ->and(PendingSteeringMessage::query()->where('author_user_id', $second->id)->where('send_key', MESSAGE_REWRITE_KEY)->exists())->toBeTrue();
})->with(['a steer of a running turn' => true, 'a turn the first person started' => false]);

it('answers 503 to a repeat that arrives while the first send runs, and sends it later', function () {
    [$thread, $user] = messageRewriteBusyThread();
    app()->instance(SendKeys::class, new SendKeys(lockWaitSeconds: 0));
    $lock = Cache::lock("thread-send-result:{$thread->id}:{$user->id}:" . MESSAGE_REWRITE_KEY . ':lock', 30);
    $lock->get();
    $input = messageRewriteSendInput(delivery: MessageDelivery::AfterTurn);

    expect(fn () => app(ThreadMessageSender::class)->send($thread, $user, $input))
        ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(503))
        ->and(PendingSteeringMessage::query()->count())->toBe(0);

    $lock->release();
    app(ThreadMessageSender::class)->send($thread, $user, $input);

    expect(PendingSteeringMessage::query()->count())->toBe(1);
});

it('holds the lock while the first request acts, so a second one cannot act beside it', function () {
    $keys = new SendKeys(lockWaitSeconds: 0);
    $runs = 0;

    $result = $keys->once('key', function () use ($keys, &$runs): array {
        $runs++;
        expect(fn () => $keys->once('key', fn (): array => ['run' => ++$runs]))->toThrow(HttpException::class);

        return ['run' => $runs];
    });

    expect($result)->toBe(['run' => 1])->and($runs)->toBe(1);
});

it('answers a repeat with the recorded message while the first send still holds the lock', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$thread] = threadWithTask();
    $user = User::factory()->create();
    $input = messageRewriteSendInput('Do it');
    app()->instance(SendKeys::class, new SendKeys(lockWaitSeconds: 0));
    $first = app(ThreadMessageSender::class)->send($thread, $user, $input);
    Cache::flush();
    Cache::lock("thread-send-result:{$thread->id}:{$user->id}:" . MESSAGE_REWRITE_KEY . ':lock', 60)->get();

    $repeat = app(ThreadMessageSender::class)->send($thread, $user, $input);

    expect($repeat->status)->toBe('sent')
        ->and($repeat->uuid)->toBe($first->uuid)
        ->and(TaskRun::query()->count())->toBe(1);
});

it('runs again after a refused first attempt', function () {
    [$thread, $user] = messageRewriteBusyThread();
    $thread->forceFill(['status' => ThreadStatus::Closed])->save();
    $input = messageRewriteSendInput(delivery: MessageDelivery::AfterTurn);

    expect(fn () => app(ThreadMessageSender::class)->send($thread, $user, $input))->toThrow(ThreadActionRefused::class, 'This thread is closed.');

    $thread->forceFill(['status' => ThreadStatus::Open])->save();

    expect(app(ThreadMessageSender::class)->send($thread->refresh(), $user, $input)->status)->toBe('queued')
        ->and(PendingSteeringMessage::query()->count())->toBe(1);
});

it('ignores a value the old web code left under the key', function () {
    [$thread, $user] = messageRewriteBusyThread();
    Cache::put("thread-send:{$thread->id}:{$user->id}:" . MESSAGE_REWRITE_KEY, true, 600);
    Cache::put("thread-send-result:{$thread->id}:{$user->id}:" . MESSAGE_REWRITE_KEY, true, 600);
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->once();

    expect(app(ThreadMessageSender::class)->send($thread, $user, messageRewriteSendInput())->status)->toBe('sent');
});

it('keeps one queued row and replays one result when the runner command throws', function () {
    [$thread, $user] = messageRewriteBusyThread();
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->once()->andThrow(new RuntimeException('runner unreachable'));
    $input = messageRewriteSendInput();

    $first = app(ThreadMessageSender::class)->send($thread, $user, $input);
    $second = app(ThreadMessageSender::class)->send($thread, $user, $input);

    expect($first->status)->toBe('queued')
        ->and($second)->toEqual($first)
        ->and(PendingSteeringMessage::query()->sole()->mode->value)->toBe('queue')
        ->and(ThreadTurnMessage::query()->count())->toBe(0);
});

it('runs queued messages one per turn in the order they were sent, and never again for a repeated key', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$thread, $user, $run] = messageRewriteBusyThread();
    $first = new ThreadMessageInput('Then update the docs', null, null, '11111111-1111-4111-8111-111111111111', MessageDelivery::AfterTurn, null);
    $second = new ThreadMessageInput('And run the linter', null, null, '22222222-2222-4222-8222-222222222222', MessageDelivery::AfterTurn, null);
    $firstAnswer = app(ThreadMessageSender::class)->send($thread, $user, $first);
    $secondAnswer = app(ThreadMessageSender::class)->send($thread, $user, $second);
    messageRewriteEndTurn($thread, $run);

    $started = app(QueuedMessageRunner::class)->afterTurn($run->refresh());
    expect($started?->prompt)->toContain('Then update the docs')->not->toContain('And run the linter');
    messageRewriteEndTurn($thread, $started);
    $last = app(QueuedMessageRunner::class)->afterTurn($started->refresh());
    expect($last?->prompt)->toContain('And run the linter')->not->toContain('Then update the docs');
    messageRewriteEndTurn($thread, $last);
    Cache::flush();
    $rows = ThreadTurnMessage::query()->count();

    expect(app(ThreadMessageSender::class)->send($thread, $user, $first)->uuid)->toBe($firstAnswer->uuid)
        ->and(app(ThreadMessageSender::class)->send($thread, $user, $second)->uuid)->toBe($secondAnswer->uuid)
        ->and(TaskRun::query()->count())->toBe(3)
        ->and(ThreadTurnMessage::query()->count())->toBe($rows)
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});

it('still answers a repeated key with the first message after a retry folded it into the description', function () {
    [$thread, $user, , $task] = messageRewriteBusyThread();
    $message = PendingSteeringMessage::query()->create(['root_task_id' => $task->rootTask()->id, 'text' => 'Then update the docs', 'source' => 'thread', 'mode' => 'queue', 'author_name' => $user->name, 'author_user_id' => $user->id, 'uuid' => '33333333-3333-4333-8333-333333333333', 'send_key' => MESSAGE_REWRITE_KEY]);

    PendingSteeringMessage::drainFor($task, $message);
    $replayed = app(ThreadMessageSender::class)->send($thread, $user, messageRewriteSendInput('Then update the docs', MessageDelivery::AfterTurn));

    expect($replayed->uuid)->toBe($message->uuid)
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});

it('restarts a stopped task once when a browser sends the message again days later', function () {
    [$thread, $user, , $task] = messageRewriteBusyThread();
    $task->forceFill(['status' => TaskStatus::Failed])->save();
    $this->mock(StoppedTaskReplies::class)->shouldReceive('handle')->once()->andReturn('Trying again with your note.');
    $input = messageRewriteSendInput('Try the second option');

    $first = app(ThreadMessageSender::class)->send($thread, $user, $input);
    $this->travel(7)->days();

    expect(app(ThreadMessageSender::class)->send($thread, $user, $input))->toEqual($first)
        ->and($first->notice)->toBe('Trying again with your note.');
});
