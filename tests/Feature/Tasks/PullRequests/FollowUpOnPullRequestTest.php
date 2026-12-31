<?php

use App\Jobs\CreatePullRequestJob;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\SyncPullRequestDescriptionJob;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    Queue::fake([RefreshPullRequestMergeabilityJob::class, SyncPullRequestDescriptionJob::class]);
    tasksG1GitHub([
        'api.github.com/repos/*/pulls?*' => Http::response([['number' => 7, 'html_url' => 'https://github.com/org/my-repo/pull/7', 'title' => 'Fix', 'head' => ['ref' => 'yak/FIX-1']]]),
        'api.github.com/repos/*/issues/7/comments' => Http::response(['id' => 1], 201),
        'api.github.com/repos/*/pulls/7' => Http::response(['number' => 7, 'html_url' => 'https://github.com/org/my-repo/pull/7', 'title' => 'Fix', 'body' => '', 'head' => ['ref' => 'yak/FIX-1']]),
    ]);
});

test('a follow-up comments on the open pull request only when it has something to say', function (array $attributes, ?string $comment) {
    $task = tasksG1Task($attributes + ['source' => 'github', 'review_replies' => []]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    $comments = Http::recorded(fn ($request) => str_ends_with($request->url(), '/issues/7/comments'))->map(fn (array $pair) => $pair[0]['body'])->values()->all();

    expect($comments)->toBe($comment === null ? [] : [$comment])
        ->and($task->fresh())->pr_number->toBe(7)->pr_url->toBe('https://github.com/org/my-repo/pull/7')->review_replies->toBeNull();
    Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls'));
    Queue::assertPushed(SyncPullRequestDescriptionJob::class, fn (SyncPullRequestDescriptionJob $job): bool => $job->prNumber === 7);
})->with([
    'answered only' => [['pushed_nothing' => true, 'result_summary' => 'The timeout is set in config/api.php.'], 'The timeout is set in config/api.php.'],
    'answered only in review replies' => [['pushed_nothing' => true, 'result_summary' => null], null],
    'pushed' => [['pushed_nothing' => false, 'result_summary' => 'Raised the timeout.'], "Yak pushed changes addressing your feedback:\n\nRaised the timeout."],
    'pushed without a summary' => [['pushed_nothing' => false, 'result_summary' => null], null],
    'pushed with a blank summary' => [['pushed_nothing' => false, 'result_summary' => "  \n"], null],
]);

test('a follow-up that changed nothing and replied nowhere says so', function () {
    app()->call([new CreatePullRequestJob(tasksG1Task(['pushed_nothing' => true, 'result_summary' => null, 'review_replies' => null])), 'handle']);

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/issues/7/comments') && $request['body'] === 'Done. I made no changes.');
});

test('a new recording on an open pull request posts no comment and opens nothing', function () {
    $task = tasksG1Task(['result_summary' => 'Recorded it again.']);

    app()->call([new CreatePullRequestJob($task, refreshOnly: true), 'handle']);

    Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    expect(YakTask::find($task->id)->pr_url)->toBeNull();
});
