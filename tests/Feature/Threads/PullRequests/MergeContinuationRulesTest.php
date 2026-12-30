<?php

use App\DataTransferObjects\TurnSpeaker;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\Stacks\StackText;
use App\Services\Threads\PullRequests\MergeContinuation;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadFamilyWork;
use Illuminate\Support\Facades\Cache;

/** A main thread with work left, whose last pull request (#7) merged an hour ago, unsaved. */
function mergeContinuationWorld(array $merged = [], array $thread = []): array
{
    $root = Thread::factory()->create(['remaining_work' => 'Add the export', ...$thread]);
    $row = (new ThreadRepository)->forceFill(['id' => 31, 'thread_id' => $root->id, 'pull_request_number' => 7, 'pull_request_closed_at' => now()->subHour(), ...$merged]);

    return [$root, $row];
}

/**
 * @param  ?Closure(Thread): void  $onStart
 * @return array{turns: list<array{Thread, ?User, string, string}>, recorded: list<array{string, ?string}>}
 */
function goOnAfterMerge(Thread $thread, ?ThreadRepository $merged, bool $mayContinue = true, ?string $keepsOpenBecause = null, bool $isClosedAfter = false, ?ArrayObject $asked = null): array
{
    $calls = ['turns' => [], 'recorded' => []];
    $family = Mockery::mock(ThreadFamilyWork::class);
    $family->shouldReceive('lastMerged')->andReturn($merged);
    $family->shouldReceive('closedOneAfter')->andReturn($isClosedAfter);
    $family->shouldReceive('reasonToStayOpen')->andReturn($keepsOpenBecause);
    $turn = Mockery::mock(ConnectionReadyTurn::class);
    $turn->shouldReceive('mayContinueAs')->andReturnUsing(function (User $person, Thread $root) use ($mayContinue, $asked): bool {
        $asked?->append([$person->id, $root->id]);

        return $mayContinue;
    });
    $turn->shouldReceive('continueFor')->andReturnUsing(function (Thread $root, ?User $person, string $text, string $sendKey, Closure $onQueued) use (&$calls): void {
        $calls['turns'][] = [$root, $person, $text, $sendKey];
        $onQueued();
    });
    $actions = Mockery::mock(ThreadActions::class);
    $actions->shouldReceive('recordByYak')->andReturnUsing(function (Thread $root, string $kind, ?string $work) use (&$calls): void {
        $calls['recorded'][] = [$kind, $work];
    });

    (new MergeContinuation($family, $turn, $actions))->start($thread);

    return $calls;
}

beforeEach(fn () => freezeTestClock());

it('goes on once in the main thread, as the person who merged', function (?bool $keepsOpen) {
    $person = User::factory()->create();
    [$root, $merged] = mergeContinuationWorld(['merged_by_user_id' => $person->id, 'merge_keeps_open' => $keepsOpen]);
    $child = Thread::factory()->child($root)->create();

    $asked = new ArrayObject;
    $calls = goOnAfterMerge($child, $merged, asked: $asked);

    expect($calls['turns'])->toHaveCount(1)
        ->and($calls['turns'][0][0]->id)->toBe($root->id)
        ->and($calls['turns'][0][1]->id)->toBe($person->id)
        ->and($calls['turns'][0][2])->toBe(StackText::afterMerge('Add the export'))
        ->and($calls['turns'][0][3])->toBe('after-merge-31-7')
        ->and($calls['recorded'])->toBe([['merge.continued', 'Add the export']])
        ->and($asked->getArrayCopy())->toBe([[$person->id, $root->id]]);
})->with([true, null]);

it('uses nobody\'s accounts unless the person who merged may be acted for', function (?int $mergedBy, bool $mayContinue) {
    $person = User::factory()->create();
    [$root, $merged] = mergeContinuationWorld(['merged_by_user_id' => $mergedBy === null ? null : $person->id + $mergedBy]);

    $calls = goOnAfterMerge($root, $merged, $mayContinue);

    expect($calls['turns'])->toHaveCount(1)->and($calls['turns'][0][1])->toBeNull();
})->with([
    'others asked too' => [0, false],
    'no person merged' => [null, true],
    'the person is gone' => [99, true],
]);

it('does not go on', function (array $merged, array $thread, array $arguments) {
    [$root, $row] = mergeContinuationWorld($merged, $thread);

    expect(goOnAfterMerge($root, ($arguments['noMerge'] ?? false) ? null : $row, keepsOpenBecause: $arguments['reason'] ?? null, isClosedAfter: $arguments['closed'] ?? false))
        ->toBe(['turns' => [], 'recorded' => []]);
})->with([
    'no work left' => [[], ['remaining_work' => null], []],
    'a closed thread' => [[], ['status' => 'closed'], []],
    'nothing merged' => [[], [], ['noMerge' => true]],
    'the person chose to close' => [['merge_keeps_open' => false], [], []],
    'waits for a message' => [['merge_waits_for_message' => true], [], []],
    'an old choice without a person' => [['merge_keeps_open' => true], [], []],
    'closed unmerged afterwards' => [[], [], ['closed' => true]],
    'something keeps it open' => [[], [], ['reason' => 'A pull request is still open.']],
]);

it('lets what a person wrote since the merge come first', function (array $message, int $minutesAgo, bool $goesOn) {
    [$root, $merged] = mergeContinuationWorld();
    ThreadTurnMessage::factory()->create([
        'task_run_id' => TaskRun::factory()->create(['thread_id' => $root->id])->id, 'source' => 'web', 'text' => 'Please stop', 'created_at' => now()->subMinutes($minutesAgo), ...$message,
    ]);

    expect(goOnAfterMerge($root, $merged)['turns'])->toHaveCount($goesOn ? 1 : 0);
})->with([
    'written after' => [[], 30, false],
    'written at the merge' => [[], 60, false],
    'written before' => [[], 61, true],
    'without text, such as a file' => [['text' => null], 30, false],
    'empty text' => [['text' => ''], 30, true],
    'no source' => [['source' => null], 30, true],
    'an answer' => [['answered_questions' => ['cancelled' => false]], 30, true],
    'a cancelled question' => [['answered_questions' => ['cancelled' => true]], 30, false],
    'a note of Yak' => [['source' => PendingSteeringMessage::YAK_SOURCES[0]], 30, true],
    'a named source' => [['source' => PendingSteeringMessage::NAMED_SOURCES[0]], 30, true],
    'an alert' => [['source' => TurnSpeaker::SENTRY_SOURCE], 30, true],
    'Yak went on already' => [['source' => null, 'send_key' => 'after-merge-31-7'], 61, false],
]);

it('takes no lock when no work is left', function () {
    [$root, $merged] = mergeContinuationWorld(thread: ['remaining_work' => null]);
    Cache::shouldReceive('lock')->never();

    expect(goOnAfterMerge($root, $merged)['turns'])->toBe([]);
});

it('reads the work again once it holds the lock of the thread', function () {
    [$root, $merged] = mergeContinuationWorld();
    $lock = Mockery::mock();
    $lock->shouldReceive('block')->once()->andReturnUsing(function (int $seconds, Closure $then) use ($root): void {
        Thread::query()->whereKey($root->id)->update(['remaining_work' => null]);
        $then();
    });
    Cache::shouldReceive('lock')->once()->with("merge-continuation:{$root->id}", 30)->andReturn($lock);

    expect(goOnAfterMerge($root, $merged)['turns'])->toBe([]);
});
