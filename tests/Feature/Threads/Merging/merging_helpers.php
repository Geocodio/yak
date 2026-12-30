<?php

use App\Jobs\Threads\CloseEndedThreadJob;
use App\Models\ArmedMerge;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Queue;

/**
 * An owner with a GitHub token, their team thread and its open pull request.
 *
 * @param  array<string, mixed>  $row
 * @param  array<string, mixed>  $user
 * @return array{0: User, 1: Thread, 2: ThreadRepository}
 */
function prMergeWorld(array $row = [], array $user = [], int $number = 7): array
{
    $owner = prMergePerson($user);
    $thread = Thread::factory()->create(['repo' => 'acme/api', 'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);
    $pullRequest = ThreadRepository::factory()->for($thread)->withPullRequest($number)->create([
        'repo' => 'acme/api', 'pull_request_url' => "https://github.com/acme/api/pull/{$number}", 'pull_request_head_sha' => 'abc123def', 'merge_position' => 1, ...$row,
    ]);
    prMergeSettings('acme/api');

    return [$owner, $thread, $pullRequest];
}

/** @param  array<string, mixed>  $attributes */
function prMergePerson(array $attributes = []): User
{
    return User::factory()->withGitHub(fake()->unique()->numberBetween(10000, 999999))->create(['github_access_token' => 'gho_owner', 'github_access_token_expires_at' => null, ...$attributes]);
}

function prMergeSettings(string $repo): void
{
    RemoteRead::put("merge-settings:{$repo}", ['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => true]);
}

/** A further open pull request of the thread, in another repository. */
function prMergeExtraRow(Thread $thread, int $number, string $repo, string $sha): ThreadRepository
{
    prMergeSettings($repo);

    return ThreadRepository::factory()->for($thread)->changes()->withPullRequest($number)->create(['repo' => $repo, 'pull_request_url' => "https://github.com/{$repo}/pull/{$number}", 'pull_request_head_sha' => $sha, 'merge_position' => $number]);
}

/** An open armed merge of the row, without the event and the job that arming makes. */
function prMergeArmed(Thread $thread, ?ThreadRepository $row, User $user, array $attributes = []): ArmedMerge
{
    return ArmedMerge::factory()->create(['thread_id' => $thread->id, 'thread_repository_id' => $row?->id, 'repo' => $row->repo ?? 'acme/web', 'pull_request_number' => $row->pull_request_number ?? 42, 'user_id' => $user->id, ...$attributes]);
}

/**
 * GitHub's GraphQL answer for one pull request: clean and approved unless overridden.
 *
 * @param  array<string, mixed>  $pullRequest
 * @param  list<array<string, mixed>>  $checks
 * @return array<string, mixed>
 */
function prMergeAnswer(array $pullRequest = [], array $checks = [], string $permission = 'WRITE'): array
{
    return ['data' => ['repository' => ['viewerPermission' => $permission, 'pullRequest' => [
        'id' => 'PR_node', 'state' => 'OPEN', 'isDraft' => false, 'headRefOid' => 'abc123def', 'mergeStateStatus' => 'CLEAN', 'reviewDecision' => null, 'viewerCanMergeAsAdmin' => false,
        'baseRef' => ['branchProtectionRule' => null],
        'latestOpinionatedReviews' => ['nodes' => []],
        'comments' => ['nodes' => []],
        'reviews' => ['nodes' => []],
        'commits' => ['nodes' => [['commit' => ['statusCheckRollup' => ['contexts' => ['nodes' => $checks]]]]]],
        ...$pullRequest,
    ]]]];
}

/** @return array<string, mixed> */
function prMergeCheck(string $name = 'tests', bool $isRequired = true, ?string $conclusion = 'SUCCESS'): array
{
    return ['__typename' => 'CheckRun', 'name' => $name, 'status' => $conclusion === null ? 'IN_PROGRESS' : 'COMPLETED', 'conclusion' => $conclusion, 'detailsUrl' => 'https://ci.example/1', 'isRequired' => $isRequired];
}

/** A merge queues the close of its thread: without this a thread looks open whatever was decided. */
function prMergeCloseThreads(): void
{
    Queue::pushed(CloseEndedThreadJob::class)->each(fn (CloseEndedThreadJob $job) => app()->call([$job, 'handle']));
}
