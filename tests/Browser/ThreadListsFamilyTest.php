<?php

use App\Enums\TaskStatus;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;

function familyOfPullRequests(User $viewer): array
{
    $root = Thread::factory()->create(['title' => 'Launch the widget', 'repo' => 'acme/app', 'created_by_user_id' => $viewer->id, 'status' => 'open']);
    $first = Thread::factory()->child($root)->create(['title' => 'Widget API', 'repo' => 'acme/app']);
    $second = Thread::factory()->child($root)->create(['title' => 'Widget page', 'repo' => 'acme/website']);
    ThreadRepository::factory()->for($first)->withPullRequest(7)->create(['repo' => 'acme/app', 'merge_position' => 1]);
    ThreadRepository::factory()->for($second)->withPullRequest(12)->create(['repo' => 'acme/website', 'merge_position' => 2]);

    return [$root, $first, $second];
}

test('the header lists every pull request of the family in merge order', function () {
    $viewer = User::factory()->create();
    [$root] = familyOfPullRequests($viewer);
    $this->actingAs($viewer);

    visit(route('threads.show', $root))
        ->assertSeeIn('[data-testid="thread-header-pull-requests"]', '2 pull requests')
        ->click('[data-testid="thread-header-pull-requests"]')
        ->assertVisible('[data-testid="thread-header-pull-requests-popup"]')
        ->assertSeeIn('[data-testid="pull-requests-heading"]', '2 of 2 pull requests open')
        ->assertSeeIn('[data-testid="pull-request-line-7"]', 'merge this one first')
        ->assertSeeIn('[data-testid="open-all-pull-requests"]', 'Open all 2 in GitHub')
        ->assertNoJavaScriptErrors();
});

test('the sidebar shows pull request numbers on the main row and on each sub-thread row', function () {
    $viewer = User::factory()->create();
    [$root, $first] = familyOfPullRequests($viewer);
    $this->actingAs($viewer);

    visit(route('threads.show', $first))
        ->assertSeeIn('[data-testid="thread-pull-requests-' . $root->public_id . '"]', '#7')
        ->assertSeeIn('[data-testid="thread-pull-requests-' . $first->public_id . '"]', '#7')
        ->assertAttribute('[data-testid="thread-row-' . $first->public_id . '"] a', 'aria-current', 'page')
        ->assertNoJavaScriptErrors();
});

test('a sub-thread row is one line with the name of its part and says when it asks you', function () {
    $viewer = User::factory()->create();
    [$root, $first, $second] = familyOfPullRequests($viewer);
    $second->update(['created_by_user_id' => $viewer->id, 'title' => 'A title that is much too long for one line in the sidebar', 'name' => 'widget-page-x1y2z', 'open_questions' => [['id' => 'q1', 'userId' => $viewer->id, 'runId' => null, 'questions' => [['text' => 'Which colour?', 'options' => ['Blue', 'Green']]], 'askedAt' => now()->toIso8601String()]]]);
    $this->actingAs($viewer);

    visit(route('threads.show', $root))
        ->assertSeeIn('[data-testid="thread-title-' . $first->public_id . '"]', 'Widget API')
        ->assertSeeIn('[data-testid="thread-title-' . $second->public_id . '"]', 'Widget page')
        ->assertSeeIn('[data-testid="thread-title-' . $second->public_id . '"]', 'asks you')
        ->assertScript("document.querySelector('[data-testid=\"thread-row-{$second->public_id}\"]').offsetHeight < 34", true)
        ->assertNoJavaScriptErrors();
});

test('a closed thread opens the Closed tab and Back to Mine returns', function () {
    $viewer = User::factory()->create();
    $thread = Thread::factory()->create(['title' => 'Old work', 'created_by_user_id' => $viewer->id, 'status' => 'closed', 'closed_at' => now()->subDay()]);
    $this->actingAs($viewer);

    visit(route('threads.show', $thread))
        ->assertAttribute('[data-testid="thread-filter-closed"]', 'aria-pressed', 'true')
        ->assertVisible('[data-testid="thread-list-back"]')
        ->click('[data-testid="thread-list-back-button"]')
        ->assertAttribute('[data-testid="thread-filter-mine"]', 'aria-pressed', 'true')
        ->assertMissing('[data-testid="thread-list-back"]')
        ->assertNoJavaScriptErrors();
});

test('the shortcuts dialog lists the keys for pull requests, questions and the board', function () {
    $this->actingAs(User::factory()->create());

    visit('/')->keys('[data-testid="app-shell"]', ['?'])
        ->assertVisible('[data-testid="shortcut-openAllPullRequests"]')
        ->assertVisible('[data-testid="shortcut-nextQuestion"]')
        ->assertVisible('[data-testid="shortcut-startPlan"]')
        ->assertVisible('[data-testid="shortcut-openBoardRow"]')
        ->assertNoJavaScriptErrors();
});

test('failures with the same title are one row with a count and say Failed in words', function () {
    $viewer = User::factory()->create();
    $threads = collect(range(1, 3))->map(function () use ($viewer) {
        $thread = Thread::factory()->create(['title' => 'Fix the flaky test', 'created_by_user_id' => $viewer->id]);
        YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Failed, 'started_by_user_id' => $viewer->id]);

        return $thread;
    });
    $this->actingAs($viewer);

    $page = visit('/threads/new')->assertSee('Fix the flaky test');
    $rows = $threads->filter(fn (Thread $thread) => $page->script("!!document.querySelector('[data-testid=\"thread-failure-count-{$thread->public_id}\"]')"));

    expect($rows)->toHaveCount(1);
    $page->assertSee('×3')->assertSee('Failed')->assertNoJavaScriptErrors();
});
