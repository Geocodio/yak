<?php

use App\Enums\ReviewState;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\ReviewQueue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/** @param  array<string, mixed>  $attributes */
function queuedPullRequest(array $attributes = []): ThreadRepository
{
    static $id = 0;

    return (new ThreadRepository)->setDateFormat('Y-m-d H:i:s')->forceFill([
        'id' => ++$id,
        'repo' => 'acme/widgets',
        'pull_request_state' => 'open',
        'pull_request_number' => 7,
        'pull_request_url' => 'https://github.com/acme/widgets/pull/7',
        'pull_request_opened_at' => '2026-11-20 10:00:00',
        'pull_request_head_sha' => 'head1',
        'pull_request_is_draft' => false,
        ...$attributes,
    ])->setRelation('repository', null);
}

/**
 * @param  list<ThreadRepository>  $rows
 * @param  list<Thread>  $children
 */
function queuedThread(array $rows, array $children = []): Thread
{
    return (new Thread)->setRelation('repositories', new Collection($rows))->setRelation('children', new Collection($children));
}

/**
 * @param  list<ThreadRepository>  $rows
 * @return array<string, mixed>|null
 */
function queueSummary(array $rows, bool $isRunning = false, ?string $drivenAt = null, string $login = 'alex'): ?array
{
    return ReviewQueue::summarize(queuedThread($rows), (new User)->forceFill(['github_login' => $login]), $isRunning, $drivenAt === null ? null : CarbonImmutable::parse($drivenAt));
}

/** @return array<string, array{state: string, commitSha: string}> */
function alexReviewed(string $state, string $commitSha = 'head1'): array
{
    return ['alex' => ['state' => $state, 'commitSha' => $commitSha]];
}

it('leaves a thread without an open pull request out and counts only open ones', function (): void {
    $merged = queuedPullRequest(['pull_request_state' => 'merged', 'pull_request_number' => 3, 'repo' => 'acme/old']);
    $approved = queuedPullRequest(['pull_request_reviews' => alexReviewed('approved')]);

    expect(queueSummary([$merged]))->toBeNull()
        ->and(queueSummary([$merged, $approved])['state'])->toBe(ReviewState::Approved->value)
        ->and(queueSummary([$merged, $approved])['pullRequests'])->toHaveCount(1);
});

it('is not reviewed until the viewer drives a turn after the pull request opened or reviews it', function (): void {
    $summary = queueSummary([queuedPullRequest()], drivenAt: '2026-11-19 10:00');

    expect($summary['state'])->toBe(ReviewState::NotReviewed->value)
        ->and($summary['pullRequests'])->toBe([['repo' => 'acme/widgets', 'number' => 7, 'url' => 'https://github.com/acme/widgets/pull/7', 'isDraft' => false, 'mergeableState' => null, 'ciStatus' => null, 'approvedByViewer' => false]])
        ->and(queueSummary([queuedPullRequest()], drivenAt: '2026-11-20 10:00')['state'])->toBe(ReviewState::BackToYou->value)
        ->and(queueSummary([queuedPullRequest(['pull_request_reviews' => alexReviewed('commented')])])['state'])->toBe(ReviewState::BackToYou->value)
        ->and(queueSummary([queuedPullRequest(['pull_request_opened_at' => null, 'pull_request_reviews' => alexReviewed('changes_requested')])])['state'])->toBe(ReviewState::BackToYou->value)
        ->and(queueSummary([queuedPullRequest(['pull_request_reviews' => alexReviewed('commented')])], isRunning: true)['state'])->toBe(ReviewState::WithYak->value);
});

it('is approved while the approval of the viewer covers the head commit', function (): void {
    $current = queueSummary([queuedPullRequest(['pull_request_reviews' => alexReviewed('approved')])], isRunning: true);
    $outdated = queueSummary([queuedPullRequest(['pull_request_reviews' => alexReviewed('approved', 'old')])]);

    expect($current['state'])->toBe(ReviewState::Approved->value)
        ->and($current['hasNewCommitsSinceApproval'])->toBeFalse()
        ->and($outdated['state'])->toBe(ReviewState::BackToYou->value)
        ->and($outdated['hasNewCommitsSinceApproval'])->toBeTrue()
        ->and(queueSummary([queuedPullRequest(['pull_request_head_sha' => null, 'pull_request_reviews' => alexReviewed('approved', 'old')])])['state'])->toBe(ReviewState::Approved->value)
        ->and(queueSummary([queuedPullRequest(['pull_request_reviews' => alexReviewed('approved')])], login: 'Alex')['state'])->toBe(ReviewState::Approved->value);
});

it('is approved only when every open pull request is approved', function (): void {
    $summary = queueSummary([queuedPullRequest(['pull_request_reviews' => alexReviewed('approved')]), queuedPullRequest(['pull_request_number' => 8, 'repo' => 'acme/other'])]);

    expect($summary['state'])->toBe(ReviewState::BackToYou->value);
});

it('counts the pull requests of sub-threads for the main thread', function (): void {
    $root = queuedThread([], [queuedThread([queuedPullRequest()])]);

    expect(ReviewQueue::summarize($root, new User, false, null)['pullRequests'])->toHaveCount(1);
});

it('names what blocks the pull request, conflicts before CI', function (array $attributes, ?string $label): void {
    expect(queueSummary([queuedPullRequest($attributes)])['blockedLabel'])->toBe($label);
})->with([
    'conflicts and failing CI' => [['pull_request_mergeable_state' => 'dirty', 'ci_status' => 'failing'], 'Conflicts'],
    'failing CI' => [['ci_status' => 'failing'], 'CI failing'],
    'CI never answered' => [['ci_status' => null, 'ci_finished_at' => '2026-03-11 10:00:00'], 'No answer from CI'],
    'nothing' => [['ci_status' => null], null],
]);

it('flags drafts and counts the approvals of other people', function (): void {
    $reviews = [...alexReviewed('approved'), 'sam' => ['state' => 'approved', 'commitSha' => 'head1'], 'kim' => ['state' => 'changes_requested', 'commitSha' => 'head1']];
    $summary = queueSummary([queuedPullRequest(['pull_request_is_draft' => true, 'pull_request_reviews' => $reviews])]);

    expect($summary['pullRequests'][0]['isDraft'])->toBeTrue()
        ->and($summary['otherApprovals'])->toBe(1);
});

it('has passing CI only when every open pull request passes', function (array $statuses, bool $isPassing): void {
    $rows = array_map(fn (?string $status): ThreadRepository => queuedPullRequest(['ci_status' => $status]), $statuses);

    expect(queueSummary($rows)['isCiPassing'])->toBe($isPassing);
})->with([
    'passing' => [['passing'], true],
    'running' => [['running'], false],
    'failing' => [['failing'], false],
    'unknown' => [[null], false],
    'one of two still running' => [['passing', 'running'], false],
]);
