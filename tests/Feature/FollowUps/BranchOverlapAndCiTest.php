<?php

use App\Enums\TaskStatus;
use App\Jobs\FlushSteeringMessagesJob;
use App\Jobs\Middleware\PreventBranchOverlap;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunFollowUpJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use Illuminate\Support\Facades\Queue;

function followupsOlderRun(array $attributes = []): YakTask
{
    Repository::factory()->create(['slug' => 'acme/web']);

    return YakTask::factory()->success()->create(['repo' => 'acme/web', 'branch_name' => 'yak/CSV-1', ...$attributes]);
}

it('keys the branch lock on the branch, or on the task when nothing is pushed to it', function (?string $branch, bool $isAnswerOnly, ?string $expected) {
    $task = YakTask::factory()->make(['id' => 12, 'repo' => 'acme/web', 'branch_name' => $branch, 'answer_only' => $isAnswerOnly]);
    $lock = new PreventBranchOverlap($task);

    expect($lock->key)->toBe($expected)
        ->and($lock->releaseAfter)->toBe(30)
        ->and($lock->expiresAfter)->toBe(4200);
})->with([
    'a code run' => ['yak/CSV-1', false, 'acme/web:yak/CSV-1'],
    'no branch' => [null, false, 'acme/web:task-12'],
    'an answer only run' => ['yak/CSV-1', true, 'acme/web:task-12'],
]);

it('guards the jobs that push with the branch lock', function (string $job) {
    $task = YakTask::factory()->make(['repo' => 'acme/web', 'branch_name' => 'yak/CSV-1']);

    expect(array_map(fn (object $middleware) => $middleware::class, (new $job($task))->middleware()))->toContain(PreventBranchOverlap::class);
})->with([RunFollowUpJob::class, RetryYakJob::class]);

it('hands the CI result of an older run to a newer run that is working', function (bool $isPassed) {
    Queue::fake();
    $older = followupsOlderRun(['status' => TaskStatus::AwaitingCi]);
    YakTask::factory()->running()->create(['parent_task_id' => $older->id, 'repo' => 'acme/web', 'branch_name' => 'yak/CSV-1']);

    (new ProcessCIResultJob($older, passed: $isPassed, output: $isPassed ? null : 'boom'))->handle();

    $queued = PendingSteeringMessage::query()->where('root_task_id', $older->id)->where('source', 'ci')->get();
    expect($older->fresh()->status)->toBe(TaskStatus::Success)
        ->and($queued)->toHaveCount($isPassed ? 0 : 1);
    if (! $isPassed) {
        expect($queued->first()->text)->toContain('boom');
    }
    Queue::assertNotPushed(RetryYakJob::class);
})->with(['failed' => [false], 'passed' => [true]]);

it('retries on a failed CI result when no newer code run is working', function (string $state, bool $isAnswerOnly) {
    Queue::fake();
    $older = followupsOlderRun(['status' => TaskStatus::AwaitingCi, 'attempts' => 0]);
    YakTask::factory()->{$state}()->create(['parent_task_id' => $older->id, 'repo' => 'acme/web', 'answer_only' => $isAnswerOnly]);

    (new ProcessCIResultJob($older, passed: false, output: 'boom'))->handle();

    expect($older->fresh()->status)->toBe(TaskStatus::Retrying);
    Queue::assertPushed(RetryYakJob::class);
})->with([
    'the newer run finished' => ['success', false],
    'only an answer only run follows' => ['running', true],
]);

it('holds queued messages while a code run works, then flushes them', function () {
    Queue::fake();
    $root = followupsOlderRun(['status' => TaskStatus::Running]);
    PendingSteeringMessage::queueFor($root, 'also do this', 'github_review');
    $factory = $this->mock(FollowUpTaskFactory::class);
    $factory->shouldReceive('create')->once()->andReturnUsing(fn () => YakTask::factory()->create(['parent_task_id' => $root->id]));

    (new FlushSteeringMessagesJob($root->id))->handle($factory);
    expect(PendingSteeringMessage::count())->toBe(1);

    $root->update(['status' => TaskStatus::AwaitingCi]);
    (new FlushSteeringMessagesJob($root->id))->handle($factory);
    expect(PendingSteeringMessage::count())->toBe(0);
});

it('does not hold queued messages for an answer only run, which never takes them', function () {
    Queue::fake();
    $root = followupsOlderRun();
    $answer = YakTask::factory()->running()->create(['parent_task_id' => $root->id, 'repo' => 'acme/web', 'answer_only' => true]);
    PendingSteeringMessage::queueFor($root, 'also do this', 'github_review');

    expect(PendingSteeringMessage::takeableFor($answer))->toBeEmpty()
        ->and(PendingSteeringMessage::takeableFor($root))->toHaveCount(1);

    $factory = $this->mock(FollowUpTaskFactory::class);
    $factory->shouldReceive('create')->once()->andReturnUsing(fn () => YakTask::factory()->create(['parent_task_id' => $root->id]));
    (new FlushSteeringMessagesJob($root->id))->handle($factory);

    expect(PendingSteeringMessage::count())->toBe(0);
});
