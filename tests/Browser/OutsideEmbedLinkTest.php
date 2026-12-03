<?php

use App\Models\PrReview;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;

beforeEach(function () {
    $this->actingAs($this->user = User::factory()->create());
});

it('keeps the thread link of a PR review an Inertia visit in the same document on the web', function () {
    $thread = Thread::factory()->create(['created_by_user_id' => $this->user->id, 'owner_user_id' => $this->user->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'example/web.app', 'pr_url' => 'https://github.com/example/web.app/pull/17']);
    PrReview::factory()->create(['repo' => 'example/web.app', 'pr_number' => 17, 'yak_task_id' => $task->id]);

    $page = visit('/pr-reviews/for/example/web.app/17')->assertPresent('[data-testid="review-thread-link"]');
    $page->script('window.__sameDocument = true; true');
    $page->click('[data-testid="review-thread-link"]')
        ->assertScript('location.pathname', "/threads/{$thread->public_id}")
        ->assertScript('window.__sameDocument', true);
});

it('keeps the repositories link of the empty PR review page an Inertia visit in the same document on the web', function () {
    $page = visit('/pr-reviews')->assertPresent('[data-testid="pr-reviews-repos-link"]');
    $page->script('window.__sameDocument = true; true');
    $page->click('[data-testid="pr-reviews-repos-link"]')
        ->assertScript('location.pathname', '/repos')
        ->assertScript('window.__sameDocument', true);
});
