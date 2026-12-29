<?php

use App\Channels\GitHub\YakPullRequests;
use App\Enums\TaskMode;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use Illuminate\Support\Facades\Bus;

beforeEach(function () {
    config()->set('yak.channels.github.app_bot_login', 'yak-bot[bot]');
    Bus::fake();
});

function isYaksPullRequest(int $number, string $author = 'alice', string $repository = 'acme/api'): bool
{
    return YakPullRequests::isYaks($repository, $number, $author);
}

it('claims a pull request the bot wrote, or a thread or task opened', function () {
    ThreadRepository::factory()->create(['repo' => 'acme/api', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/api/pull/7', 'pull_request_opened_by_yak' => true]);
    app(ThreadPullRequestSync::class)->recordOpened(ThreadRepository::factory()->create(['repo' => 'acme/api']), 8, 'https://github.com/acme/api/pull/8', 'Opened');
    YakTask::factory()->create(['pr_opened_at' => now(), 'pr_url' => 'https://github.com/acme/api/pull/9']);

    expect([isYaksPullRequest(1, 'Yak-Bot[bot]'), isYaksPullRequest(7), isYaksPullRequest(8), isYaksPullRequest(9)])->toBe([true, true, true, true])
        ->and([isYaksPullRequest(17), isYaksPullRequest(7, repository: 'acme/web'), isYaksPullRequest(1)])->toBe([false, false, false]);
});

it('does not claim a pull request of a person that Yak only reviews, targets, started from or links', function () {
    YakTask::factory()->create(['mode' => TaskMode::Review, 'pr_opened_at' => now(), 'pr_url' => 'https://github.com/acme/api/pull/7']);
    YakTask::factory()->create(['targets_external_pr' => true, 'pr_opened_at' => now(), 'pr_url' => 'https://github.com/acme/api/pull/8']);
    YakTask::factory()->create(['pr_url' => 'https://github.com/acme/api/pull/9', 'pr_opened_at' => null]);
    app(ThreadPullRequestSync::class)->recordLinked(ThreadRepository::factory()->create(['repo' => 'acme/api']), ['number' => 10, 'html_url' => 'https://github.com/acme/api/pull/10', 'title' => 'By hand']);

    expect(array_map(fn (int $number): bool => isYaksPullRequest($number), [7, 8, 9, 10]))->toBe([false, false, false, false]);
});
