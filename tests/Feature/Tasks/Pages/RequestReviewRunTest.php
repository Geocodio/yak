<?php

use App\Actions\RequestReReview;
use App\DataTransferObjects\ReReviewOutcome;
use App\DataTransferObjects\TaskActionOutcome;
use App\Enums\RepositoryPermission;
use App\Enums\TaskStatus;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Tasks\TaskActions;

it('links the new review thread only for a person who can see it', function (bool $isPrivate) {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'pr_url' => 'https://github.com/acme/web/pull/4']);
    $reviewThread = $isPrivate ? Thread::factory()->private()->create() : Thread::factory()->create();
    $review = YakTask::factory()->create(['thread_id' => $reviewThread->id]);
    $this->mock(RequestReReview::class)->shouldReceive('__invoke')->andReturn(new ReReviewOutcome($review, true, false, 'Yak reviews it.'));
    $run = ActionRun::factory()->create(['status' => 'pending']);

    (new RunThreadTaskActionJob($run->id, $thread->id, $user->id, RunThreadTaskActionJob::REQUEST_REVIEW))->handle();

    expect($run->fresh()->result)->toBe(['sentence' => 'Yak reviews it.', 'threadId' => $isPrivate ? null : $reviewThread->public_id]);
})->with(['a team thread' => false, 'another person private thread' => true]);

it('checks the request again when the job runs', function (string $action, bool $hasThread) {
    askGitHubWhoOpensRepositories();
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
    $user = User::factory()->withGitHub(101, 'jane')->create();
    $thread = $hasThread ? Thread::factory()->create(['repo' => 'acme/web']) : null;
    $task = YakTask::factory()->create(['thread_id' => $thread?->id, 'repo' => 'acme/web', 'status' => TaskStatus::Failed, 'pr_url' => 'https://github.com/acme/web/pull/4']);
    $this->mock(RequestReReview::class)->shouldNotReceive('__invoke');
    $this->mock(TaskActions::class)->shouldNotReceive('retry', 'rerunReview');
    $run = ActionRun::factory()->create(['status' => 'pending']);

    (new RunThreadTaskActionJob($run->id, $thread?->id, $user->id, $action, $task->id))->handle();

    expect($run->fresh())->status->toBe('failed')->message->toBe(RunThreadTaskActionJob::REFUSED_SENTENCE);
})->with([
    'request review' => [RunThreadTaskActionJob::REQUEST_REVIEW, true],
    'retry' => [RunThreadTaskActionJob::RETRY, true],
    'retry of a task in a thread' => [RunThreadTaskActionJob::RETRY_TASK, true],
    'retry of a task without a thread' => [RunThreadTaskActionJob::RETRY_TASK, false],
    're-run of a review' => [RunThreadTaskActionJob::RERUN_REVIEW, false],
]);

it('runs a task action for a person who still may', function () {
    $people = askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
    $user = User::factory()->withGitHub(101, 'jane')->create();
    letOpen($repository, RepositoryPermission::Write, $user);
    $people->forget();
    $task = YakTask::factory()->create(['thread_id' => null, 'repo' => 'acme/web']);
    $this->mock(TaskActions::class)->shouldReceive('retry')->once()->andReturn(new TaskActionOutcome('queued', 'Yak tries again.'));
    $run = ActionRun::factory()->create(['status' => 'pending']);

    (new RunThreadTaskActionJob($run->id, null, $user->id, RunThreadTaskActionJob::RETRY_TASK, $task->id))->handle();

    expect($run->fresh())->status->toBe('done');
});
