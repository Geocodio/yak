<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\RunFollowUpJob;
use App\Models\User;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

test('a follow-up keeps the branch and the people, and records who wrote it', function () {
    [$starter, $owner] = User::factory()->count(2)->create();
    $head = YakTask::factory()->success()->create([
        'pr_url' => 'https://github.com/acme/web/pull/9', 'pr_number' => 9, 'branch_name' => 'feature/csv',
        'targets_external_pr' => true, 'summon_review_comment_id' => 111,
        'author_name' => 'Original Starter', 'responsible_name' => 'Owner Person',
        'started_by_user_id' => $starter->id, 'responsible_user_id' => $owner->id, 'slack_user_id' => 'U_REQUESTER',
    ]);

    $child = app(FollowUpTaskFactory::class)->create($head, 'Rename the flag', 'slack', authorName: 'Replier', summonReviewCommentId: 222, slackFollowUpUserId: 'U_REPLIER');

    expect($child->parent_task_id)->toBe($head->id)
        ->and($child->branch_name)->toBe('feature/csv')
        ->and($child->targets_external_pr)->toBeTrue()
        ->and($child->summon_review_comment_id)->toBe(222)
        ->and($child->author_name)->toBe('Replier')
        ->and($child->responsible_name)->toBe('Owner Person')
        ->and($child->started_by_user_id)->toBe($starter->id)
        ->and($child->responsible_user_id)->toBe($owner->id)
        ->and($child->slack_user_id)->toBe('U_REQUESTER')
        ->and($child->slack_follow_up_user_id)->toBe('U_REPLIER');
    Queue::assertPushed(RunFollowUpJob::class, 1);
});

test('a follow-up on a Yak branch with nobody responsible makes its writer responsible', function () {
    $head = YakTask::factory()->success()->create(['pr_url' => 'https://github.com/acme/web/pull/8', 'branch_name' => 'yak/x', 'responsible_name' => null]);

    $child = app(FollowUpTaskFactory::class)->create($head, 'Handle the empty state', 'github', authorName: 'Follow Upper');

    expect($child->targets_external_pr)->toBeFalse()
        ->and($child->summon_review_comment_id)->toBeNull()
        ->and($child->responsible_name)->toBe('Follow Upper');
});

test('a finished research task takes a read-only follow-up', function () {
    $head = YakTask::factory()->success()->create([
        'mode' => TaskMode::Research, 'session_id' => 'sess_research', 'pr_url' => null, 'branch_name' => null,
        'slack_channel' => 'C1', 'slack_thread_ts' => '1.2', 'external_id' => 'SLACK-1',
    ]);

    $child = app(FollowUpTaskFactory::class)->create($head, 'Which is cheapest?', 'slack');

    expect($child->parent_task_id)->toBe($head->id)
        ->and($child->mode)->toBe(TaskMode::Research)
        ->and($child->session_id)->toBe('sess_research')
        ->and($child->slack_channel)->toBe('C1')
        ->and($child->external_id)->toBe("SLACK-1-followup-{$child->id}")
        ->and($child->pr_url)->toBeNull()
        ->and($child->branch_name)->toBeNull()
        ->and($child->fresh()->dispatched_at)->not->toBeNull();
    Queue::assertPushed(ResearchFollowUpJob::class, fn (ResearchFollowUpJob $job): bool => $job->task->is($child));
    Queue::assertNotPushed(RunFollowUpJob::class);
});

test('a failed research task and a merged pull request take no follow-up', function () {
    $failed = YakTask::factory()->success()->create(['mode' => TaskMode::Research, 'pr_url' => null, 'status' => TaskStatus::Failed]);
    $merged = YakTask::factory()->merged()->create(['branch_name' => 'yak/M-1']);
    $withoutPullRequest = YakTask::factory()->success()->create(['pr_url' => null]);

    expect($failed->acceptsFollowUp())->toBeFalse()
        ->and($withoutPullRequest->acceptsFollowUp())->toBeFalse()
        ->and(app(FollowUpTaskFactory::class)->create($merged, 'too late', 'dashboard'))->toBeNull();
    Queue::assertNothingPushed();
});

test('the backfill stamps started_at on finished follow-ups and leaves everything else', function () {
    $root = YakTask::factory()->create(['status' => TaskStatus::Success, 'started_at' => null, 'completed_at' => now()]);
    $finished = YakTask::factory()->create(['parent_task_id' => $root->id, 'status' => TaskStatus::Success, 'started_at' => null, 'completed_at' => now()]);
    $queued = YakTask::factory()->create(['parent_task_id' => $root->id, 'status' => TaskStatus::Pending, 'started_at' => null, 'completed_at' => null]);

    (require base_path('database/migrations/2026_08_28_132235_backfill_started_at_on_follow_up_runs.php'))->up();

    expect($finished->fresh()->started_at?->toDateTimeString())->toBe($finished->created_at->toDateTimeString())
        ->and($queued->fresh()->started_at)->toBeNull()
        ->and($root->fresh()->started_at)->toBeNull();
});
