<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\TaskRunKind;
use App\Enums\TurnState;
use App\Jobs\RecordThreadStatesJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

it('update_steps replaces the list', function () {
    $thread = Thread::factory()->create(['steps' => [['title' => 'Old', 'state' => 'done']]]);

    $result = app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'update_steps', ['steps' => [
        ['title' => 'Read the code', 'state' => 'done'],
        ['title' => 'Write the export', 'state' => 'active'],
        ['title' => 'Test it', 'state' => 'pending'],
    ]]));

    expect($result->isError)->toBeFalse()
        ->and($thread->fresh()->steps)->toBe([
            ['title' => 'Read the code', 'state' => 'done'],
            ['title' => 'Write the export', 'state' => 'active'],
            ['title' => 'Test it', 'state' => 'pending'],
        ])
        ->and($thread->fresh()->page_revision)->toBe(1);
});

it('update_steps refreshes the open thread lists, and the same list again does not', function () {
    $thread = Thread::factory()->create();
    $steps = [['title' => 'Write the export', 'state' => 'active']];
    // Creating the thread already queued a pass, which holds the unique lock.
    $lock = Cache::lock('laravel_unique_job:' . RecordThreadStatesJob::class . ':' . $thread->id);
    $lock->forceRelease();
    Bus::fake([RecordThreadStatesJob::class]);

    app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'update_steps', ['steps' => $steps]));
    $lock->forceRelease();
    app(YakToolRouter::class)->handle($thread, new YakToolCall('c2', 'update_steps', ['steps' => $steps]));

    Bus::assertDispatchedTimes(RecordThreadStatesJob::class, 1);
});

it('update_steps cuts the list at 30 and refuses a list that is not steps', function () {
    $thread = Thread::factory()->create();
    $many = array_map(fn (int $number): array => ['title' => "Step {$number}", 'state' => 'pending'], range(1, 40));

    app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'update_steps', ['steps' => $many]));
    expect($thread->fresh()->steps)->toHaveCount(30);

    $bad = app(YakToolRouter::class)->handle($thread, new YakToolCall('c2', 'update_steps', ['steps' => 'nope']));
    expect($bad->isError)->toBeTrue()->and($thread->fresh()->steps)->toHaveCount(30);
});

it('a new request starts without the steps of the last one, and a retry keeps them', function (array $start, bool $isNewRequest) {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    [$thread, $task] = threadWithTask();
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Completed]);
    $steps = [['title' => 'Write the export', 'state' => 'done']];
    $thread->forceFill(['steps' => $steps])->save();

    app(ThreadTurns::class)->start($task, ...['driver' => User::factory()->create(), 'model' => null, ...$start]);

    expect($thread->fresh()->steps)->toBe($isNewRequest ? null : $steps);
})->with([
    'an answer' => [['prompt' => 'The new one.', 'answersQuestion' => true], true],
    'messages from the queue' => [['prompt' => '', 'shownText' => ''], true],
    'an event on the pull request' => [['prompt' => 'This pull request has merge conflicts.', 'kind' => TaskRunKind::RepositoryEvent], true],
    'review feedback' => [['prompt' => 'Fix the feedback.', 'intent' => ReviewAddressFlow::INTENT_ADDRESS], true],
    'an answer to a held step' => [['prompt' => 'Allowed.', 'intent' => StepHolds::ANSWER_INTENT], false],
    'a retry' => [['prompt' => 'Try again.', 'kind' => TaskRunKind::Retry], false],
]);
