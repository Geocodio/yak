<?php

use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\Repos\ThreadRepositoryBranches;

it('knows an extra repository by its short name', function () {
    $extra = ThreadRepository::factory()->state(['repo' => 'acme/lib'])->changes()->make();

    expect($extra->shortName())->toBe('lib')
        ->and($extra->isExtra())->toBeTrue()
        ->and(ThreadRepository::factory()->make()->isPrimary())->toBeTrue();
});

it('assigns the thread branch to every changes row without one', function () {
    $thread = Thread::factory()->create(['branch' => 'yak/t']);
    $first = ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/lib', 'branch' => null]);
    $context = ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'branch' => null]);
    $own = ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/other', 'branch' => 'yak/own']);

    app(ThreadRepositoryBranches::class)->assign($thread);

    expect([$first->fresh()->branch, $context->fresh()->branch, $own->fresh()->branch])->toBe(['yak/t', null, 'yak/own']);
});

it('treats a merged pull request as not open', function () {
    $url = 'https://github.com/acme/lib/pull/4';
    YakTask::factory()->create(['pr_url' => $url, 'pr_merged_at' => now()]);

    expect(ThreadRepository::factory()->changes()->make(['pull_request_url' => $url])->hasOpenPullRequest())->toBeFalse()
        ->and(ThreadRepository::factory()->changes()->make()->hasOpenPullRequest())->toBeFalse();
});

it('treats a task with an open pr_url as open', function () {
    $url = 'https://github.com/acme/lib/pull/5';
    YakTask::factory()->create(['pr_url' => $url]);

    expect(ThreadRepository::factory()->changes()->make(['pull_request_url' => $url])->hasOpenPullRequest())->toBeTrue();
});
