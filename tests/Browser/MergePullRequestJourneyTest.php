<?php

use App\Jobs\RecordThreadStatesJob;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\ThreadPush;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\RepositoryRemoteReads;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';

test('a person merges a ready pull request from the menu, the next thread opens and the merged one moves to Merged', function () {
    // GitHub is asked again after a merge; that refresh has its own tests.
    Queue::fake([RefreshPullRequestMergeabilityJob::class, RefreshSiblingBlocksJob::class]);
    Http::fake([
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['viewerPermission' => 'WRITE', 'pullRequest' => [
            'id' => 'PR_node7', 'state' => 'OPEN', 'isDraft' => false, 'headRefOid' => 'abc123def', 'mergeStateStatus' => 'CLEAN', 'reviewDecision' => 'APPROVED',
            'viewerCanMergeAsAdmin' => false, 'baseRef' => null, 'latestOpinionatedReviews' => ['nodes' => []],
            'commits' => ['nodes' => [['commit' => ['statusCheckRollup' => ['contexts' => ['nodes' => []]]]]]],
        ]]]]),
        'api.github.com/repos/acme/api/pulls/7/merge' => Http::response(['merged' => true]),
        '*' => Http::response([]),
    ]);

    $person = User::factory()->withGitHub()->create(['github_access_token' => 'gho_person', 'github_access_token_expires_at' => null]);
    $this->actingAs($person);
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    RemoteRead::put(RepositoryRemoteReads::key($repository, 'required-checks'), ['present' => false, 'names' => []]);
    RemoteRead::put('merge-settings:acme/api', ['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => true]);
    $thread = Thread::factory()->create(['owner_user_id' => $person->id, 'created_by_user_id' => $person->id, 'repo' => 'acme/api']);
    $next = Thread::factory()->create(['owner_user_id' => $person->id, 'created_by_user_id' => $person->id, 'repo' => 'acme/api', 'title' => 'Fix the export']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api']);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(7)->create([
        'repo' => 'acme/api', 'pull_request_head_sha' => 'abc123def', 'pull_request_mergeable_state' => 'clean', 'ci_status' => 'passing',
        'pull_request_reviews' => ['ana' => ['state' => 'approved', 'commitSha' => 'abc123def']], 'merge_position' => 1,
    ]);

    $page = visit(route('threads.show', $thread));
    clickWhenReady($page, '[data-testid="view-pull-request-menu"]');
    clickWhenReady($page, '[data-testid="merge-button"]');
    // A merge that closes the thread opens the next thread in the sidebar at once.
    $nextPath = json_encode(route('threads.show', $next, false), JSON_THROW_ON_ERROR);
    $page->script("(async () => { for (let attempt = 0; attempt < 200 && window.location.pathname !== {$nextPath}; attempt++) { await new Promise((resolve) => setTimeout(resolve, 50)); } })()");
    $page->assertPathIs(route('threads.show', $next, false))
        ->assertSeeIn('[data-testid="thread-title"]', 'Fix the export');

    // The state pass is faked for every test; the worker's pass moves the merged thread to its new sidebar group.
    (new RecordThreadStatesJob($thread->id))->handle(app(ThreadPush::class));
    waitUntilPresent($page, '[data-testid="thread-group-merged"]');

    $page->assertSeeIn('[data-testid="thread-group-merged"] [data-testid="thread-group-count"]', '1')
        ->assertNoJavaScriptErrors();
});
