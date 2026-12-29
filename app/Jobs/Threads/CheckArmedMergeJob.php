<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService;
use App\Channels\GitHub\GitHubAsPerson;
use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\GitHubRequestFailed;
use App\Http\Resources\ReviewStatusData;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\ReviewAddressRound;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Services\Threads\PullRequests\ArmedMerges;
use App\Services\Threads\PullRequests\PullRequestMerger;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Looks at one armed merge and decides: wait, pause, hold, or merge. It reads the pull request as the person who armed
 * the merge, so the merge happens under their rights, and in this order:
 *
 * 1. closed or merged elsewhere, or armed more than a day ago: cancelled. The person may not merge there: failed
 * 2. waiting for a push: pins to the new head once it moved, or to the same head when the turn ended without a push. A
 *    pull request that no thread holds is pinned to its head at the first check, which then goes on
 * 3. a comment or a review after the merge was armed, or a head other than the pinned one: paused. While Yak fixes
 *    review feedback, its own replies, reviews and fix commits do not pause it, and the merge waits until the review
 *    is done
 * 4. a failing check, changes requested, conflicts, a branch behind its base, a draft: held
 * 5. checks still running (every check when the base requires none), or no check yet in the first minutes: waits
 * 6. checks done and an approval still required, or another block GitHub keeps: held
 * 7. otherwise merges the pinned commit through {@see PullRequestMerger}, the code of the Merge button. When Yak
 *    pushed fixes since the person saw the pinned commit, it does not merge: it says the pull request is ready and
 *    ends (`cancelled`, `ready`), so the person looks at the fixes first. A merge that only tells always ends that way,
 *    and new comments and commits do not pause it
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

    /** How long after a turn ends a merge that waits for its push still waits, before it arms on the current head. */
    public const int PUSH_GRACE_SECONDS = 300;

    /** Blockers of {@see PullRequestMerger} that pass by themselves. */
    private const array PASSING_BLOCKERS = [PullRequestMerger::STILL_WORKING_OUT, PullRequestMerger::CHECKS_RUNNING];

    public int $tries = 1;

    public function __construct(public readonly int $armedMergeId) {}

    public function handle(GitHubAsPerson $github, PullRequestMerger $merger, ArmedMerges $armedMerges): void
    {
        $armed = ArmedMerge::query()->find($this->armedMergeId);
        $row = $armed?->pullRequest();

        if ($armed === null || $row === null) {
            // An older release armed it without naming the pull request, and the row that did is deleted.
            if ($armed?->state === 'armed') {
                $armedMerges->move($armed, 'cancelled', null, notify: false);
            }

            return;
        }

        // One check at a time for each pull request: of two merges checked together, the second would call the merge of the
        // first a failure. One that is skipped here is checked again by `yak:armed-merges:check`.
        Cache::lock("armed-merge:{$row->repo}#{$row->pull_request_number}", 120)->get(fn () => $this->check($github, $merger, $armedMerges));
    }

    private function check(GitHubAsPerson $github, PullRequestMerger $merger, ArmedMerges $armedMerges): void
    {
        $armed = ArmedMerge::query()->with(['user', 'threadRepository', 'thread'])->find($this->armedMergeId);
        $row = $armed?->pullRequest();
        $user = $armed?->user;

        if ($armed === null || $armed->state !== 'armed' || $row === null || $user === null) {
            return;
        }

        $armed->forceFill(['checked_at' => now()])->save();

        if ($armed->armed_at->lt(now()->subHours(self::EXPIRES_AFTER_HOURS))) {
            $armedMerges->move($armed, 'cancelled', 'expired');

            return;
        }

        // A thread that the person cannot see can hold the pull request: its review counts, and the person hears nothing of it.
        $reviewRow = $row->exists ? $row : app(ReviewLoop::class)->rowOfNumber($row->repo, (int) $row->pull_request_number) ?? $row;
        $isReviewLoopMerge = $this->isReviewLoopMerge($armed, $reviewRow);

        try {
            $state = $github->pullRequest($user, Repository::githubNameFor($row->repo), (int) $row->pull_request_number);
        } catch (GitHubNeedsToken) {
            $armedMerges->move($armed, 'failed', 'needs_token', ['message' => "{$user->name} needs to connect GitHub again."]);

            return;
        } catch (GitHubRequestFailed $failure) {
            // Any other failure passes: the next check tries again.
            if ($failure->isForbidden) {
                $armedMerges->move($armed, 'failed', 'refused', ['message' => $failure->getMessage()]);
            }

            return;
        }

        if ($state === null) {
            $repoName = Repository::githubNameFor($row->repo);
            $armedMerges->move($armed, 'failed', 'refused', ['message' => "GitHub does not show {$repoName}#{$row->pull_request_number} to {$user->name}, or Yak's GitHub app is not installed there."]);

            return;
        }

        if ($state['state'] !== 'OPEN') {
            // The webhook about the merge can come after this check, which ends the armed merge that holds the choice. A merge
            // in Yak can write who merged while GitHub answers, so the database decides whether the row is still free.
            if ($state['state'] === 'MERGED' && $armed->keeps_open !== null) {
                ThreadRepository::query()->whereKey($row->id)->whereNull('merge_keeps_open')->whereNull('merged_by_user_id')
                    ->update(['merge_keeps_open' => $armed->keeps_open, 'merged_by_user_id' => $armed->user_id]);
            }

            $armedMerges->move($armed, 'cancelled', $state['state'] === 'MERGED' ? 'merged_elsewhere' : 'closed', notify: false);

            return;
        }

        if (! $armed->tells_only && in_array($state['viewerPermission'], ['READ', 'TRIAGE'], true)) {
            $armedMerges->move($armed, 'failed', 'refused', ['message' => "{$user->name} may not merge in " . Repository::githubNameFor($row->repo) . '.']);

            return;
        }

        if ($armed->head_sha === null && $armed->waits_for_push_from === null && ! $row->exists) {
            $armedMerges->pin($armed, $state['headSha']);
        }

        if ($armed->head_sha === null) {
            // Comments before the push belong to the work that the push answers. A turn that ended without a push
            // leaves the head where it was: after a grace period the merge arms on that head.
            if ($state['headSha'] !== $armed->waits_for_push_from || $this->endedWithoutPush($armed)) {
                $armedMerges->pin($armed, $state['headSha']);
            }

            return;
        }

        $since = CarbonImmutable::instance($armed->armed_at);
        $reviewStatus = $isReviewLoopMerge ? ReviewStatusData::for($reviewRow->refresh()) : null;
        $yakLogin = $reviewStatus === null ? null : app(AppService::class)->knownAppBotLogin();
        $newActivity = array_values(array_filter($state['activity'], fn (array $item): bool => CarbonImmutable::parse($item['at'])->gt($since) && ($yakLogin === null || strcasecmp($item['author'], $yakLogin) !== 0)));

        if ($newActivity !== [] && ! $armed->tells_only) {
            $latest = $newActivity[count($newActivity) - 1];
            // Everyone who reads the thread sees the card, and they may not be able to open another repository.
            $isTextShown = ! $armed->isOutside() || $row->repo === $armed->thread?->repo || Repository::isKnownPublic($row->repo);
            $armedMerges->move($armed, 'paused', $latest['kind'], ['author' => $latest['author'], 'excerpt' => $isTextShown ? $latest['excerpt'] : '', 'url' => $latest['url'], 'reviewState' => $latest['reviewState'], 'count' => count($newActivity)]);

            return;
        }

        // Which commits are the fix turn's is stored when it ends, so a new head is judged only after that.
        if ($state['headSha'] !== $armed->head_sha && ! $armed->tells_only && ThreadRepository::query()->where('pull_request_url', $row->pull_request_url)->whereNotNull('review_fix_run_id')->exists()) {
            return;
        }

        if ($state['headSha'] !== $armed->head_sha && ! $armed->tells_only && ($reviewStatus === null || ! $this->isOnlyReviewFixesSince($armed, $row))) {
            $armedMerges->move($armed, 'paused', 'commit', ['fromSha' => $armed->head_sha, 'toSha' => $state['headSha']]);

            return;
        }

        // Yak still works on the review, or a person must answer or act: the merge waits for it. Where Yak reviews
        // nothing, a person who only wants to be told waits for the checks alone.
        $isUnreviewed = $reviewStatus !== null && $reviewStatus['at'] === null && in_array($reviewStatus['key'], ['off', 'skipped', 'not_reviewed', 'unreviewed_commits'], true);

        if ($reviewStatus !== null && ! in_array($reviewStatus['key'], ['ready', 'reviewed'], true) && ! ($armed->tells_only && $isUnreviewed)) {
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

        // Checks are done; an approval that GitHub still requires does not come by waiting.
        if ($state['reviewDecision'] === 'REVIEW_REQUIRED') {
            $armedMerges->move($armed, 'held', 'approval_needed', ['approvals' => $state['approvals'], 'required' => $state['requiredApprovals']]);

            return;
        }

        if ($armed->tells_only || $state['headSha'] !== $armed->head_sha) {
            $armedMerges->move($armed, 'cancelled', 'ready', ['sha' => $state['headSha']]);

            return;
        }

        $result = $merger->attempt($user, $row, $armed->head_sha, $armed->method, false, keepsOpen: $armed->keeps_open);

        match ($result['outcome']) {
            'merged' => $armedMerges->move($armed, 'merged', 'merged', ['sha' => $armed->head_sha, 'branchDeleted' => $result['branchDeleted']]),
            'head_moved' => $armedMerges->move($armed, 'paused', 'commit', ['fromSha' => $armed->head_sha, 'toSha' => $result['headSha']]),
            'needs_token' => $armedMerges->move($armed, 'failed', 'needs_token', ['message' => "{$user->name} needs to connect GitHub again."]),
            'refused' => $armedMerges->move($armed, 'failed', 'refused', ['message' => $result['reason'] ?? 'GitHub refused the merge.']),
            'blocked' => $this->holdOrWait($armedMerges, $armed, $result['blockers']),
        };
    }

    /**
     * Holds a merge that GitHub blocks for a reason waiting does not fix. Only "still working out the merge state" and
     * checks that started running between the two reads are left for the next check.
     *
     * @param  list<array{kind: string, label: string, detail: string, fix: string|null}>  $blockers
     */
    private function holdOrWait(ArmedMerges $armedMerges, ArmedMerge $armed, array $blockers): void
    {
        $lasting = array_values(array_filter($blockers, fn (array $blocker): bool => ! in_array($blocker['label'], self::PASSING_BLOCKERS, true)));

        if ($lasting !== []) {
            $armedMerges->move($armed, 'held', 'blocked', ['blockers' => array_map(fn (array $blocker): string => $blocker['label'], $lasting)]);
        }
    }

    /**
     * Whether Yak's review loop is part of this merge: it works on the pull request now, it will review the new commits
     * after the quiet time, a person must answer it, or a
     * fix turn pushed since the merge was armed. Once it is, it stays so: a fix turn that fails or stops must not let
     * the merge through. Without a loop only the checks and GitHub's rules count.
     */
    private function isReviewLoopMerge(ArmedMerge $armed, ThreadRepository $row): bool
    {
        if ($armed->waits_for_review || $armed->tells_only) {
            return true;
        }

        if (! $row->exists) {
            return false;
        }

        $status = ReviewStatusData::for($row);
        $isPart = $status['tone'] === 'work' || ($status['key'] === 'unreviewed_commits' && $status['at'] !== null) || $status['hasOpenQuestion'] || ReviewAddressRound::query()->where('pr_url', $row->pull_request_url)->where('created_at', '>=', $armed->armed_at->startOfSecond())->exists();

        if ($isPart) {
            $armed->forceFill(['waits_for_review' => true])->save();
        }

        return $isPart;
    }

    /**
     * Whether every commit after the one the person saw is one a fix turn pushed, read from GitHub. Fails closed: a
     * commit list that cannot be read, or one without the pinned commit, says no.
     */
    private function isOnlyReviewFixesSince(ArmedMerge $armed, ThreadRepository $row): bool
    {
        $pushed = ReviewAddressRound::query()->where('pr_url', $row->pull_request_url)->pluck('pushed_shas')->flatten()->filter()->all();

        if ($pushed === []) {
            return false;
        }

        try {
            $commits = app(AppService::class)->listPullRequestCommits((int) config('yak.channels.github.installation_id'), Repository::githubNameFor($row->repo), (int) $row->pull_request_number);
        } catch (\Throwable) {
            return false;
        }

        $shas = array_column($commits, 'sha');
        $seen = array_search($armed->head_sha, $shas, true);

        return $seen !== false && array_all(array_slice($shas, $seen + 1), fn (string $sha): bool => in_array($sha, $pushed, true));
    }

    /**
     * Whether the turn that was to push has ended without a push: no turn runs, one finished after the merge was armed,
     * and the grace period for the push after it has passed.
     */
    private function endedWithoutPush(ArmedMerge $armed): bool
    {
        $thread = $armed->thread;

        if ($thread === null || ThreadTurns::activeTurn($thread) !== null) {
            return false;
        }

        $finishedAt = TaskRun::query()->where('thread_id', $thread->id)->where('finished_at', '>=', $armed->armed_at)->max('finished_at');

        return $finishedAt !== null && CarbonImmutable::parse($finishedAt)->lt(now()->subSeconds(self::PUSH_GRACE_SECONDS));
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
