<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\GitHubAsPerson;
use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\GitHubRequestFailed;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Services\Threads\PullRequests\ArmedMerges;
use App\Services\Threads\PullRequests\PullRequestMerger;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Looks at one armed merge and decides: wait, pause, hold, or merge. It reads the pull request as the person who armed
 * the merge, so the merge happens under their rights, and in this order:
 *
 * 1. closed or merged elsewhere, or armed more than a day ago: cancelled
 * 2. waiting for a push: pins to the new head once it moved, else waits
 * 3. a comment or a review after the merge was armed, or a head other than the pinned one: paused
 * 4. a failing check, changes requested, conflicts, a branch behind its base, a draft: held
 * 5. checks still running (every check when the base requires none), or no check yet in the first minutes: waits
 * 6. otherwise merges the pinned commit through {@see PullRequestMerger}, the code of the Merge button
 *
 * Webhooks queue it when something changes on the pull request; `yak:armed-merges:check` queues it every minute.
 */
class CheckArmedMergeJob implements ShouldQueue
{
    use Queueable;

    /** How long a merge waits for checks or a push before Yak gives up on it. */
    public const int EXPIRES_AFTER_HOURS = 24;

    /** How long a pull request without any check waits for CI to report one before it merges. */
    public const int FIRST_CHECK_GRACE_SECONDS = 180;

    public int $tries = 1;

    public function __construct(public readonly int $armedMergeId) {}

    public function handle(GitHubAsPerson $github, PullRequestMerger $merger, ArmedMerges $armedMerges): void
    {
        Cache::lock("armed-merge:{$this->armedMergeId}", 120)->get(fn () => $this->check($github, $merger, $armedMerges));
    }

    private function check(GitHubAsPerson $github, PullRequestMerger $merger, ArmedMerges $armedMerges): void
    {
        $armed = ArmedMerge::query()->with(['user', 'threadRepository', 'thread'])->find($this->armedMergeId);
        $row = $armed?->threadRepository;
        $user = $armed?->user;

        if ($armed === null || $armed->state !== 'armed' || $row === null || $user === null) {
            return;
        }

        $armed->forceFill(['checked_at' => now()])->save();

        if ($armed->armed_at->lt(now()->subHours(self::EXPIRES_AFTER_HOURS))) {
            $armedMerges->move($armed, 'cancelled', 'expired');

            return;
        }

        try {
            $state = $github->pullRequest($user, Repository::githubNameFor($row->repo), (int) $row->pull_request_number);
        } catch (GitHubNeedsToken) {
            $armedMerges->move($armed, 'failed', 'needs_token', ['message' => "{$user->name} needs to connect GitHub again."]);

            return;
        } catch (GitHubRequestFailed) {
            return; // The next check tries again.
        }

        if ($state === null || $state['state'] !== 'OPEN') {
            $armedMerges->move($armed, 'cancelled', $state !== null && $state['state'] === 'MERGED' ? 'merged_elsewhere' : 'closed', notify: false);

            return;
        }

        if ($armed->head_sha === null) {
            if ($state['headSha'] === $armed->waits_for_push_from) {
                return;
            }

            // Comments before the push belong to the work that the push answers.
            $armedMerges->pin($armed, $state['headSha']);

            return;
        }

        $since = CarbonImmutable::instance($armed->armed_at);
        $newActivity = array_values(array_filter($state['activity'], fn (array $item): bool => CarbonImmutable::parse($item['at'])->gt($since)));

        if ($newActivity !== []) {
            $latest = $newActivity[count($newActivity) - 1];
            $armedMerges->move($armed, 'paused', $latest['kind'], ['author' => $latest['author'], 'excerpt' => $latest['excerpt'], 'url' => $latest['url'], 'reviewState' => $latest['reviewState'], 'count' => count($newActivity)]);

            return;
        }

        if ($state['headSha'] !== $armed->head_sha) {
            $armedMerges->move($armed, 'paused', 'commit', ['fromSha' => $armed->head_sha, 'toSha' => $state['headSha']]);

            return;
        }

        $hold = $this->hold($state, $merger);

        if ($hold !== null) {
            $armedMerges->move($armed, 'held', $hold[0], $hold[1]);

            return;
        }

        if ($this->isWaiting($state, $armed)) {
            return;
        }

        $result = $merger->attempt($user, $row, $armed->head_sha, $armed->method, false);

        match ($result['outcome']) {
            'merged' => $armedMerges->move($armed, 'merged', 'merged', ['sha' => $armed->head_sha, 'branchDeleted' => $result['branchDeleted']]),
            'head_moved' => $armedMerges->move($armed, 'paused', 'commit', ['fromSha' => $armed->head_sha, 'toSha' => $result['headSha']]),
            'needs_token' => $armedMerges->move($armed, 'failed', 'needs_token', ['message' => "{$user->name} needs to connect GitHub again."]),
            'refused' => $armedMerges->move($armed, 'failed', 'refused', ['message' => $result['reason'] ?? 'GitHub refused the merge.']),
            // GitHub changed its mind between the two reads; the next check looks again.
            'blocked' => null,
        };
    }

    /**
     * What the person should decide on before Yak merges, or null.
     *
     * @param  array{isDraft: bool, mergeStateStatus: string, changesRequestedBy: list<string>, checks: list<array{name: string, isFailing: bool, isRunning: bool, isRequired: bool, url: string|null}>}  $state
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    private function hold(array $state, PullRequestMerger $merger): ?array
    {
        $failing = $merger->failingChecks($state);

        return match (true) {
            $failing !== [] => ['check_failed', ['checks' => array_column($failing, 'name')]],
            $state['changesRequestedBy'] !== [] => ['changes_requested', ['by' => $state['changesRequestedBy']]],
            $state['mergeStateStatus'] === 'DIRTY' => ['conflicts', []],
            $state['mergeStateStatus'] === 'BEHIND' => ['behind', []],
            $state['isDraft'] => ['draft', []],
            default => null,
        };
    }

    /**
     * Whether checks still run: required ones, or any one when the base requires none. A pull request with no check
     * at all gets a few minutes for CI to report before it counts as green.
     *
     * @param  array{mergeStateStatus: string, checks: list<array{name: string, isFailing: bool, isRunning: bool, isRequired: bool, url: string|null}>}  $state
     */
    private function isWaiting(array $state, ArmedMerge $armed): bool
    {
        if ($state['checks'] === []) {
            return $armed->armed_at->gt(now()->subSeconds(self::FIRST_CHECK_GRACE_SECONDS));
        }

        $hasRequired = array_any($state['checks'], fn (array $check): bool => $check['isRequired']);

        return array_any($state['checks'], fn (array $check): bool => $check['isRunning'] && ($check['isRequired'] || ! $hasRequired))
            || $state['mergeStateStatus'] === 'UNKNOWN';
    }
}
