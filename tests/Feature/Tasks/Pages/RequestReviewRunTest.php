<?php

use App\Actions\RequestReReview;
use App\DataTransferObjects\ReReviewOutcome;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;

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
