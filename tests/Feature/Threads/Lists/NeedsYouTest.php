<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\ThreadStatus;
use App\Models\CoOwnerRequest;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\NeedsYouCount;
use App\Services\Threads\NeedsYouTasks;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../../../Support/AppApiHelpers.php';

it('lists the question of a task without a thread, leaves open threads to their rows and counts both once', function () {
    ['user' => $user, 'other' => $other] = needsYouWorld();
    $this->actingAs($other);

    $items = NeedsYouTasks::for($user);

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray([
            'type' => 'task',
            'title' => 'Pick a retry policy',
            'needsYouReason' => 'question',
            'needsYouLabel' => 'Asked you a question',
            'taskId' => YakTask::query()->withoutGlobalScopes()->where('description', 'Pick a retry policy')->value('public_id'),
        ])
        ->and(array_column(NeedsYouTasks::for($user, 'retry'), 'title'))->toBe(['Pick a retry policy'])
        ->and(NeedsYouTasks::for($user, '100%_'))->toBe([]);
    $this->actingAs($user);
    expect(ThreadList::for($user)['needsYouCount'])->toBe(4)
        ->and(NeedsYouCount::for($user))->toBe(5)
        ->and(NeedsYouCount::for($user, 4))->toBe(5);

    DB::enableQueryLog();
    NeedsYouTasks::count($user);

    expect(DB::getQueryLog())->toHaveCount(1);
});

it('lists the 50 newest task items and counts them all', function () {
    $user = User::factory()->create();
    foreach (range(1, 51) as $number) {
        needyTask($user, "Question {$number}")->forceFill(['updated_at' => now()->subMinutes(60 - $number)])->saveQuietly();
    }

    $items = NeedsYouTasks::for($user);

    expect($items)->toHaveCount(50)
        ->and($items[0]['title'])->toBe('Question 51')
        ->and(NeedsYouCount::for($user, 0))->toBe(51);
});

it('has nothing for a new person or for a decided co-owner request', function () {
    $user = User::factory()->create();
    CoOwnerRequest::factory()->create(['asked_user_ids' => [$user->id], 'status' => CoOwnerRequestStatus::Approved]);

    expect(NeedsYouTasks::for($user))->toBe([])->and(NeedsYouCount::for($user))->toBe(0);
});

it('asks nothing about a closed thread', function () {
    $user = User::factory()->create();
    $closed = Thread::factory()->private($user)->create(['status' => ThreadStatus::Closed]);
    needyTask($user, 'Question of a closed thread', $closed);
    needyTask($user, 'Plain question');

    expect(array_column(NeedsYouTasks::for($user, includesCoOwnerOnOpenThread: true), 'title'))->toBe(['Plain question'])
        ->and(NeedsYouCount::for($user))->toBe(1);
});

it('lists a co-owner request once, as a task only when its task has no thread', function (string $thread, int $count, int $items, int $appItems) {
    $user = User::factory()->create();
    $task = YakTask::factory()->awaitingCoOwner()->create(['repo' => 'Acme/acme']);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'asked_user_ids' => [$user->id]]);

    if ($thread === 'closed') {
        Thread::query()->findOrFail($task->fresh()->thread_id)->forceFill(['status' => ThreadStatus::Closed])->saveQuietly();
    } elseif ($thread === 'none') {
        $task->forceFill(['thread_id' => null])->saveQuietly();
    }

    $listed = NeedsYouTasks::for($user, includesCoOwnerOnOpenThread: true);

    expect(NeedsYouCount::for($user))->toBe($count)
        ->and(NeedsYouTasks::for($user))->toHaveCount($items)
        ->and($listed)->toHaveCount($appItems);

    if ($listed !== []) {
        expect(array_keys($listed[0]))->toBe(['type', 'taskId', 'threadId', 'title', 'needsYouReason', 'needsYouLabel', 'isPrivate', 'lastActivityAt'])
            ->and($listed[0]['needsYouReason'])->toBe('co_owner');
    }
})->with([
    'open' => ['open', 1, 0, 1],
    'closed' => ['closed', 0, 0, 0],
    'none' => ['none', 1, 1, 1],
]);
