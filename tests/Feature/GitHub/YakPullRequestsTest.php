<?php

use App\Channels\GitHub\YakPullRequests;
use App\Enums\TaskMode;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use Illuminate\Support\Facades\Bus;

beforeEach(function () {
    config()->set('yak.channels.github.app_bot_login', 'yak-bot[bot]');
});

it('knows the bot author', function () {
    expect(YakPullRequests::isYaks('acme/api', 7, 'Yak-Bot[bot]'))->toBeTrue();
});

it('knows a person authored pull request recorded on a thread', function () {
    ThreadRepository::factory()->create(['repo' => 'acme/api', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/api/pull/7', 'pull_request_opened_by_yak' => true]);

    expect(YakPullRequests::isYaks('acme/api', 7, 'alice'))->toBeTrue();
});

it('knows a person authored pull request recorded on a task', function () {
    YakTask::factory()->create(['pr_opened_at' => now(), 'pr_url' => 'https://github.com/acme/api/pull/7']);

    expect(YakPullRequests::isYaks('acme/api', 7, 'alice'))->toBeTrue();
});

it('does not claim a pull request that only a review task records', function () {
    YakTask::factory()->create(['mode' => TaskMode::Review, 'pr_opened_at' => now(), 'pr_url' => 'https://github.com/acme/api/pull/7']);

    expect(YakPullRequests::isYaks('acme/api', 7, 'alice'))->toBeFalse();
});

it('does not claim an unrecorded pull request', function () {
    ThreadRepository::factory()->create(['repo' => 'acme/api', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/api/pull/7', 'pull_request_opened_by_yak' => true]);

    expect(YakPullRequests::isYaks('acme/api', 8, 'alice'))->toBeFalse()
        ->and(YakPullRequests::isYaks('acme/web', 7, 'alice'))->toBeFalse()
        ->and(YakPullRequests::isYaks('acme/api', 17, 'alice'))->toBeFalse();
});

it('does not claim a pull request a person opened that a thread only links', function () {
    Bus::fake();
    $row = ThreadRepository::factory()->create(['repo' => 'acme/api']);
    app(ThreadPullRequestSync::class)->recordLinked($row, ['number' => 9, 'html_url' => 'https://github.com/acme/api/pull/9', 'title' => 'By hand']);

    expect(YakPullRequests::isYaks('acme/api', 9, 'alice'))->toBeFalse();
});

it('claims a pull request a thread opened', function () {
    Bus::fake();
    $row = ThreadRepository::factory()->create(['repo' => 'acme/api']);
    app(ThreadPullRequestSync::class)->recordOpened($row, 9, 'https://github.com/acme/api/pull/9', 'Opened');

    expect(YakPullRequests::isYaks('acme/api', 9, 'alice'))->toBeTrue();
});

it('does not claim a person\'s pull request that a task only targets', function () {
    YakTask::factory()->create(['targets_external_pr' => true, 'pr_opened_at' => now(), 'pr_url' => 'https://github.com/acme/api/pull/7']);

    expect(YakPullRequests::isYaks('acme/api', 7, 'alice'))->toBeFalse();
});

it('does not claim a pull request a task was only started from', function () {
    YakTask::factory()->create(['pr_url' => 'https://github.com/acme/api/pull/7', 'pr_opened_at' => null]);

    expect(YakPullRequests::isYaks('acme/api', 7, 'alice'))->toBeFalse();
});
