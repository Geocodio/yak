<?php

use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

it('stores the GitHub author of an opened or linked pull request and keeps it when a payload has none', function () {
    $row = ThreadRepository::factory()->for(Thread::factory()->create())->create(['repo' => 'acme/api']);
    $sync = app(ThreadPullRequestSync::class);

    $sync->recordOpened($row, 5, 'https://github.com/acme/api/pull/5', 'Title', ['user' => ['login' => 'janecooper']]);
    expect($row->refresh()->pull_request_author_login)->toBe('janecooper');

    $sync->recordLinked($row, ['number' => 5, 'html_url' => 'https://github.com/acme/api/pull/5', 'user' => ['login' => 'yak-app[bot]']]);
    expect($row->refresh()->pull_request_author_login)->toBe('yak-app[bot]');

    $sync->recordLinked($row, ['number' => 5, 'html_url' => 'https://github.com/acme/api/pull/5']);
    expect($row->refresh()->pull_request_author_login)->toBe('yak-app[bot]');
});

it('clears the author with the ended pull request', function () {
    $thread = Thread::factory()->create();
    $row = ThreadRepository::factory()->for($thread)->withPullRequest(5, 'merged')->create(['repo' => 'acme/api', 'pull_request_author_login' => 'janecooper', 'pull_request_head_sha' => 'aaa']);

    $row->recordPush($thread, 'bbb');

    expect($row->refresh()->pull_request_author_login)->toBeNull();
});
