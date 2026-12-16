<?php

use App\Channels\GitHub\YakPullRequests;
use App\Enums\TaskMode;
use App\Models\ThreadRepository;
use App\Models\YakTask;

beforeEach(function () {
    config()->set('yak.channels.github.app_bot_login', 'yak-bot[bot]');
});

it('knows the bot author', function () {
    expect(YakPullRequests::isYaks('acme/api', 7, 'Yak-Bot[bot]'))->toBeTrue();
});

it('knows a person authored pull request recorded on a thread', function () {
    ThreadRepository::factory()->create(['repo' => 'acme/api', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/api/pull/7']);

    expect(YakPullRequests::isYaks('acme/api', 7, 'alice'))->toBeTrue();
});

it('knows a person authored pull request recorded on a task', function () {
    YakTask::factory()->create(['pr_url' => 'https://github.com/acme/api/pull/7']);

    expect(YakPullRequests::isYaks('acme/api', 7, 'alice'))->toBeTrue();
});

it('does not claim a pull request that only a review task records', function () {
    YakTask::factory()->create(['mode' => TaskMode::Review, 'pr_url' => 'https://github.com/acme/api/pull/7']);

    expect(YakPullRequests::isYaks('acme/api', 7, 'alice'))->toBeFalse();
});

it('does not claim an unrecorded pull request', function () {
    ThreadRepository::factory()->create(['repo' => 'acme/api', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/api/pull/7']);

    expect(YakPullRequests::isYaks('acme/api', 8, 'alice'))->toBeFalse()
        ->and(YakPullRequests::isYaks('acme/web', 7, 'alice'))->toBeFalse()
        ->and(YakPullRequests::isYaks('acme/api', 17, 'alice'))->toBeFalse();
});
