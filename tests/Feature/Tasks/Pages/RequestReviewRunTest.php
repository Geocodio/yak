<?php

use App\Actions\RequestReReview;
use App\DataTransferObjects\ReReviewOutcome;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;

it('answers the sentence of the requested review', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'pr_url' => 'https://github.com/acme/web/pull/4']);
    $review = YakTask::factory()->create();
    $this->mock(RequestReReview::class)->shouldReceive('__invoke')->andReturn(new ReReviewOutcome($review, false, 'Yak reviews it.'));
    $run = ActionRun::factory()->create(['status' => 'pending']);

    (new RunThreadTaskActionJob($run->id, $thread->id, $user->id, RunThreadTaskActionJob::REQUEST_REVIEW))->handle();

    expect($run->fresh()->result)->toBe(['sentence' => 'Yak reviews it.']);
});
