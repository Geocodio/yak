<?php

use App\Enums\TurnState;
use App\Jobs\Threads\MergePullRequestJob;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\PullRequests\ThreadPullRequestsPanel;
use App\Services\Threads\Reviews\ReviewLoop;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

it('stops a running fix turn once GitHub has merged, and the loop stays stopped for that person', function (): void {
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'interrupt')->byDefault();
    ['thread' => $thread, 'jane' => $jane, 'review' => $review] = addressScenario();
    $thread->update(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet', 'branch' => 'yak/export']);
    addressFinding($review, 'must_fix');
    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214' => Http::response(['state' => 'open', 'head' => ['sha' => 'a41c9e2000000000000000000000000000000000']])]);
    app(ReviewLoop::class)->advance('https://github.com/acme/app/pull/214');
    $fixTurn = TaskRun::query()->where('thread_id', $thread->id)->sole();
    $row = ThreadRepository::query()->where('pull_request_url', 'https://github.com/acme/app/pull/214')->firstOrFail();
    $jane->forceFill([...User::factory()->withGitHub()->raw(), 'name' => 'Jane Cooper', 'email' => $jane->email, 'github_access_token' => 'gho_jane', 'github_access_token_expires_at' => null])->save();
    RemoteRead::put('merge-settings:acme/app', ['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => true]);
    expect(app(ThreadPullRequestsPanel::class)->build($thread->refresh(), $jane)['afterMerge']['staysOpenBecause'])->toBeNull();
    $turnWhenMerged = null;
    Http::fake([
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['viewerPermission' => 'WRITE', 'pullRequest' => ['id' => 'PR_214', 'state' => 'OPEN', 'isDraft' => false, 'headRefOid' => 'a41c9e2000000000000000000000000000000000', 'mergeStateStatus' => 'CLEAN', 'reviewDecision' => null, 'viewerCanMergeAsAdmin' => false, 'baseRef' => ['branchProtectionRule' => null], 'latestOpinionatedReviews' => ['nodes' => []], 'comments' => ['nodes' => []], 'reviews' => ['nodes' => []], 'commits' => ['nodes' => []]]]]]),
        'api.github.com/repos/acme/app/pulls/214/merge' => function () use (&$turnWhenMerged, $fixTurn) {
            $turnWhenMerged = $fixTurn->fresh()->turn_state;

            return Http::response(['merged' => true]);
        },
    ]);

    $run = ActionRuns::start($thread, MergePullRequestJob::kindFor($row->id), $jane);
    (new MergePullRequestJob($run->id, $jane->id, $row->id, 'a41c9e2000000000000000000000000000000000', null, false))->handle();

    expect($run->refresh()->result['outcome'])->toBe('merged')->and($run->result['closesThread'])->toBeTrue()
        ->and($turnWhenMerged)->toBe(TurnState::Running)->and($fixTurn->refresh()->turn_state)->toBe(TurnState::Interrupted)->and($fixTurn->stopped_by_user_id)->toBe($jane->id);
});
