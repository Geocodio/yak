<?php

use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Jobs\ReRequestReviewJob;
use App\Models\GitHubInstallationToken;
use App\Models\TaskLog;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function followupsReviewedTask(array $logins): YakTask
{
    config()->set('yak.channels.github.installation_id', 4242);
    GitHubInstallationToken::factory()->create(['installation_id' => 4242, 'token' => 't', 'expires_at' => now()->addHour()]);

    return YakTask::factory()->success()->create(['repo' => 'acme/web', 'pr_number' => 9, 'pr_url' => 'https://github.com/acme/web/pull/9', 're_request_review_from' => $logins]);
}

it('queues the re-request on success only when reviewers are stored', function (?array $logins, int $expected) {
    Queue::fake([ReRequestReviewJob::class]);
    $task = YakTask::factory()->awaitingCi()->create(['re_request_review_from' => $logins]);

    $task->update(['status' => TaskStatus::Success]);

    Queue::assertPushed(ReRequestReviewJob::class, $expected);
})->with(['reviewers' => [['alice'], 1], 'none' => [null, 0]]);

it('asks GitHub to request the stored reviewers again', function () {
    Http::fake(['api.github.com/*' => Http::response([], 201)]);

    (new ReRequestReviewJob(followupsReviewedTask(['alice', 'bob'])))->handle(app(AppService::class));

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/repos/acme/web/pulls/9/requested_reviewers')
        && $request['reviewers'] === ['alice', 'bob']);
});

it('asks nobody on a pull request that a thread holds', function () {
    $task = followupsReviewedTask(['alice']);
    ThreadRepository::factory()->changes()->create(['repo' => 'acme/web', 'pull_request_number' => 9, 'pull_request_url' => $task->pr_url]);

    (new ReRequestReviewJob($task))->handle(app(AppService::class));

    Http::assertNothingSent();
});

it('logs a refusal from GitHub without failing', function () {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'nope'], 422)]);
    $task = followupsReviewedTask(['alice']);

    (new ReRequestReviewJob($task))->handle(app(AppService::class));

    $log = TaskLog::where('yak_task_id', $task->id)->where('level', 'warning')->sole();
    expect($log->message)->toBe('GitHub declined the review re-request')
        ->and($log->metadata['reviewers'])->toBe(['alice']);
});
