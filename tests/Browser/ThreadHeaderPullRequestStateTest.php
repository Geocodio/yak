<?php

use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;

test('the header chip of a merged pull request says Merged', function () {
    $this->actingAs(User::factory()->create());
    $thread = Thread::factory()->create(['status' => 'closed', 'closed_at' => now(), 'close_reason' => 'pr_merged']);
    ThreadRepository::factory()->for($thread)->withPullRequest(123)->create(['pull_request_state' => 'merged']);

    visit(route('threads.show', $thread))
        ->assertSeeIn('[data-testid="thread-header-pr-state"]', 'Merged')
        ->screenshot(filename: 'thread-header-pr-merged')
        ->assertNoJavaScriptErrors();
});

test('the header chip of a pull request closed without merging says Closed', function () {
    $this->actingAs(User::factory()->create());
    $thread = Thread::factory()->create(['status' => 'closed', 'closed_at' => now(), 'close_reason' => 'pr_closed']);
    ThreadRepository::factory()->for($thread)->withPullRequest(124)->create(['pull_request_state' => 'closed']);

    visit(route('threads.show', $thread))
        ->assertSeeIn('[data-testid="thread-header-pr-state"]', 'Closed')
        ->assertNoJavaScriptErrors();
});
