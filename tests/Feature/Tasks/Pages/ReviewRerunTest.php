<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\RunYakReviewJob;
use App\Models\YakTask;
use App\Services\Tasks\TaskActions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

it('runs a finished review again on the current head of the pull request', function () {
    useGitHubAppKey();
    config()->set('yak.channels.github.installation_id', 12345);
    linkGitHubPerson();
    $task = YakTask::factory()->create([
        'mode' => TaskMode::Review,
        'status' => TaskStatus::Success,
        'repo' => 'acme/api',
        'context' => json_encode(['pr_number' => 7]),
        'pr_body_update' => 'stale description',
        'review_replies' => ['abc' => 'stale reply'],
        'sandbox_host' => 'local',
    ]);
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/api/pulls/7' => Http::response([
            'number' => 7,
            'head' => ['sha' => 'abc123', 'ref' => 'feature/x', 'repo' => ['full_name' => 'acme/api']],
            'base' => ['sha' => 'def456', 'ref' => 'main'],
            'user' => ['login' => 'octocat', 'id' => TEST_GITHUB_PERSON_ID],
            'title' => 'A PR',
            'body' => 'Body',
        ]),
    ]);

    app(TaskActions::class)->rerunReview($task);

    Queue::assertPushed(RunYakReviewJob::class, 1);
    expect($task->fresh())
        ->status->toBe(TaskStatus::Pending)
        ->sandbox_host->toBeNull()
        ->pr_body_update->toBeNull()
        ->review_replies->toBeNull()
        ->branch_name->toBe('feature/x')
        ->and(json_decode((string) $task->fresh()->context, true))->toMatchArray(['pr_number' => 7, 'head_sha' => 'abc123', 'base_sha' => 'def456', 'review_scope' => 'full']);
});

it('refuses to run a task that is not a review', function () {
    $task = YakTask::factory()->create(['mode' => TaskMode::Fix]);

    expect(fn () => app(TaskActions::class)->rerunReview($task))->toThrow(ThreadActionRefused::class);
    Queue::assertNothingPushed();
});
