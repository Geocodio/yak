<?php

use App\Jobs\RunFollowUpJob;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

function followupsChild(YakTask $parent, mixed ...$arguments): ?YakTask
{
    return app(FollowUpTaskFactory::class)->create($parent, ...$arguments);
}

it('creates a pending task that continues the parent and starts it', function () {
    $parent = YakTask::factory()->success()->create([
        'source' => 'linear', 'repo' => 'web', 'branch_name' => 'yak/CSV-1', 'session_id' => 'sess_parent', 'pr_url' => 'https://github.com/acme/web/pull/9',
        'pr_number' => 9, 'linear_agent_session_id' => 'agent-sess-1', 'external_id' => 'LINEAR-ENG-42',
    ]);

    $child = followupsChild($parent, 'Handle the empty state', 'dashboard');

    expect($child->only(['parent_task_id', 'branch_name', 'session_id', 'pr_url', 'pr_number', 'repo', 'source', 'linear_agent_session_id', 'description', 'author_name', 're_request_review_from']))->toBe([
        'parent_task_id' => $parent->id, 'branch_name' => 'yak/CSV-1', 'session_id' => 'sess_parent', 'pr_url' => 'https://github.com/acme/web/pull/9',
        'pr_number' => 9, 'repo' => 'web', 'source' => 'dashboard', 'linear_agent_session_id' => null, 'description' => 'Handle the empty state',
        'author_name' => null, 're_request_review_from' => null,
    ])
        ->and($child->status->value)->toBe('pending')
        ->and($child->external_id)->toBe('LINEAR-ENG-42-followup-' . $child->id);
    Queue::assertPushed(RunFollowUpJob::class, fn (RunFollowUpJob $job) => $job->task->id === $child->id);
});

it('creates and starts nothing for a merged or closed pull request', function (string $state) {
    expect(followupsChild(YakTask::factory()->{$state}()->create(), 'too late', 'dashboard'))->toBeNull()
        ->and(YakTask::count())->toBe(1);
    Queue::assertNothingPushed();
})->with(['merged', 'closedWithoutMerge']);

it('chains onto the newest code run and keeps the external id rooted', function () {
    $root = YakTask::factory()->success()->create(['external_id' => 'ENG-42', 'session_id' => 's0']);
    $head = YakTask::factory()->create(['parent_task_id' => $root->id, 'session_id' => 's1', 'pr_url' => $root->pr_url, 'created_at' => now()->addMinute()]);
    $answer = YakTask::factory()->success()->create(['parent_task_id' => $head->id, 'session_id' => 's2', 'answer_only' => true, 'created_at' => now()->addMinutes(2)]);

    $child = followupsChild($answer, 'next', 'github');

    expect($child->only(['parent_task_id', 'session_id', 'answer_only', 'external_id']))->toBe([
        'parent_task_id' => $head->id, 'session_id' => 's1', 'answer_only' => false, 'external_id' => 'ENG-42-followup-' . $child->id,
    ]);
});

it('stores the author and the distinct non empty reviewer logins', function (array $logins, ?array $expected) {
    $parent = YakTask::factory()->success()->create();

    $child = followupsChild($parent, 'Fix it', 'github', authorName: 'Alex', reRequestReviewFrom: $logins);

    expect($child->author_name)->toBe('Alex')
        ->and($child->re_request_review_from)->toBe($expected);
})->with([
    'two reviewers' => [['alice', 'bob'], ['alice', 'bob']],
    'blanks and repeats' => [['alice', '', 'alice'], ['alice']],
    'only blanks' => [[''], null],
]);
