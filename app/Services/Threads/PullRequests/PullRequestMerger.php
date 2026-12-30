<?php

namespace App\Services\Threads\PullRequests;

use App\Actions\RecordPullRequestOutcome;
use App\Channels\GitHub\GitHubAsPerson;
use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\GitHubRequestFailed;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadFamilyWork;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Sleep;

/**
 * Merges one pull request as a person, only the commit they saw. Asks GitHub for the merge state first, merges at
 * once when GitHub says it is clean (or unstable with only optional checks failing), and otherwise answers with
 * the blockers and the fix for each, never merging. A bypass merge needs the explicit flag and GitHub's word that
 * the person may skip the rules, and is never offered past conflicts or a draft. On a base without required checks a failing check is a blocker of Yak's own (GitHub
 * would merge); `force` merges past exactly that, and past nothing GitHub enforces. The row can be unsaved, for a pull
 * request that no thread holds: nothing is then recorded on it.
 *
 * @phpstan-type Blocker array{kind: 'failing_check'|'conflicts'|'behind'|'missing_approval'|'draft'|'other', label: string, detail: string, fix: 'ask_yak'|'update_branch'|'request_review'|null}
 * @phpstan-type MergeResult array{
 *     outcome: 'merged'|'head_moved'|'blocked'|'refused'|'needs_token',
 *     rowId: int,
 *     number: int|null,
 *     method: string|null,
 *     branchDeleted: bool,
 *     headSha: string|null,
 *     reason: string|null,
 *     blockers: list<Blocker>,
 *     canBypass: bool,
 *     canMergeAnyway: bool,
 *     bypassRole: string|null,
 *     url: string|null,
 *     closesThread: bool,
 * }
 */
class PullRequestMerger
{
    /** GitHub's verdicts that let a pull request merge. `unstable` is checked for required failures below. */
    private const MERGEABLE = ['CLEAN', 'HAS_HOOKS', 'UNSTABLE'];

    /** The labels of the blockers that pass by themselves. */
    public const string STILL_WORKING_OUT = 'GitHub is still working out the merge state';

    public const string CHECKS_RUNNING = 'Required checks are running';

    /** How many times the merge state is read while GitHub still answers UNKNOWN. */
    private const STATE_READS = 3;

    private const REFRESH_AFTER_SECONDS = 15;

    public function __construct(
        private readonly GitHubAsPerson $github,
        private readonly RepositoryMergeSettings $settings,
        private readonly RecordPullRequestOutcome $outcome,
        private readonly ThreadFamilyWork $familyWork,
    ) {}

    /**
     * @param  bool|null  $keepsOpen  whether the thread stays open after the merge; null leaves it to what the agent says is left
     * @return MergeResult
     */
    public function attempt(User $user, ThreadRepository $row, string $seenHeadSha, ?string $requestedMethod, bool $bypass, bool $force = false, ?bool $keepsOpen = null): array
    {
        $repoName = Repository::githubNameFor($row->repo);
        $number = (int) $row->pull_request_number;

        try {
            $state = $this->github->pullRequest($user, $repoName, $number);

            // GitHub computes the merge state on demand, so a first read can come back UNKNOWN.
            for ($read = 1; $read < self::STATE_READS && $state !== null && $state['mergeStateStatus'] === 'UNKNOWN'; $read++) {
                Sleep::sleep(2);
                $state = $this->github->pullRequest($user, $repoName, $number);
            }
        } catch (GitHubNeedsToken) {
            return $this->result($row, 'needs_token');
        } catch (GitHubRequestFailed $failure) {
            return $this->result($row, 'refused', ['reason' => $failure->getMessage()]);
        }

        if ($state === null || $state['state'] !== 'OPEN') {
            return $this->result($row, 'refused', ['reason' => $state === null ? 'GitHub cannot find this pull request.' : 'This pull request is already ' . strtolower($state['state']) . '.']);
        }

        if ($state['headSha'] !== $seenHeadSha) {
            return $this->result($row, 'head_moved', ['headSha' => $state['headSha']]);
        }

        if ($state['mergeStateStatus'] === 'UNKNOWN') {
            $this->recordMergeState($row, $state['mergeStateStatus']);

            return $this->result($row, 'blocked', ['blockers' => [['kind' => 'other', 'label' => self::STILL_WORKING_OUT, 'detail' => 'Try again in a moment.', 'fix' => null]], 'headSha' => $state['headSha']]);
        }

        $blockers = $this->blockers($state);

        if ($blockers !== []) {
            $canBypass = $state['canBypass'] && ! $this->hasUnbypassableBlocker($blockers);
            $canMergeAnyway = $this->isOnlyYaksOwnBlocker($state);

            if ((! $bypass || ! $canBypass) && ! ($force && $canMergeAnyway)) {
                $this->recordMergeState($row, $state['mergeStateStatus']);

                return $this->result($row, 'blocked', ['blockers' => $blockers, 'canBypass' => $canBypass, 'canMergeAnyway' => $canMergeAnyway, 'bypassRole' => $canBypass ? $this->bypassRole($state['viewerPermission']) : null, 'headSha' => $state['headSha']]);
            }
        }

        $settings = $this->settings->forJob($row->repo);
        $method = $this->method($settings, $user, $requestedMethod);
        // Before the merge: GitHub's webhook about it can queue the close of the thread at once.
        $this->recordChoice($row, $keepsOpen, $user->id);
        $merge = $this->github->merge($user, $repoName, $number, $seenHeadSha, $method);

        if (! $merge['ok']) {
            // A 5xx can hide a merge that went through: the webhook then still needs the choice.
            if ($merge['status'] < 500 || $this->isStillOpen($user, $repoName, $number)) {
                $this->recordChoice($row, null, null);
            }

            // GitHub answers 409 when the head commit is no longer the one sent.
            return $merge['status'] === 409
                ? $this->result($row, 'head_moved')
                : $this->result($row, 'refused', ['reason' => $merge['message'] ?? 'GitHub refused the merge.', 'method' => $method]);
        }

        // Only now: a merge GitHub refuses leaves Yak's work going.
        rescue(fn () => $this->stopFixTurn($row, $user));
        $user->forceFill(['last_merge_method' => $method])->save();

        if ($row->pull_request_url !== null) {
            $this->outcome->record($row->pull_request_url, true, via: 'yak');
        }

        if ($row->exists) {
            RefreshPullRequestMergeabilityJob::dispatch($repoName, $number);
        }

        return $this->result($row, 'merged', ['method' => $method, 'branchDeleted' => (bool) ($settings['deletesBranchOnMerge'] ?? false), 'closesThread' => $this->closesThread($row)]);
    }

    /**
     * Keeps what GitHub just said about a merge that it stopped, so the page starts from the same facts as the blockers and
     * sees them clear. The refresh waits a moment: GitHub has only just answered.
     */
    private function recordMergeState(ThreadRepository $row, string $status): void
    {
        if ($row->exists) {
            $row->forceFill(['pull_request_mergeable_state' => strtolower($status)])->save();
            RefreshPullRequestMergeabilityJob::dispatch(Repository::githubNameFor($row->repo), (int) $row->pull_request_number)->delay(self::REFRESH_AFTER_SECONDS);
        }
    }

    private function recordChoice(ThreadRepository $row, ?bool $keepsOpen, ?int $mergedByUserId): void
    {
        if ($row->exists) {
            $row->forceFill(['merge_keeps_open' => $keepsOpen, 'merged_by_user_id' => $mergedByUserId])->save();
        }
    }

    /**
     * Whether GitHub says, a moment after an answer that was lost, that the pull request did not merge. False when it does not answer.
     */
    private function isStillOpen(User $user, string $repoName, int $number): bool
    {
        Sleep::sleep(2);

        try {
            return ($this->github->pullRequest($user, $repoName, $number)['state'] ?? null) === 'OPEN';
        } catch (GitHubNeedsToken|GitHubRequestFailed) {
            return false;
        }
    }

    /**
     * A fix turn that runs now would push to a merged branch: it stops, and stays stopped for this person.
     */
    private function stopFixTurn(ThreadRepository $row, User $user): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $turn = $thread === null ? null : ThreadTurns::activeTurn($thread);

        if ($thread !== null && ReviewLoop::isFixTurn($turn) && $row->review_fix_run_id === $turn?->id) {
            app(ThreadTurns::class)->stop($thread, $user, pausesQueue: false);
        }
    }

    /**
     * Whether the merge ends the thread: nothing and nobody keeps its family open, so the queued close goes through. A closed
     * sub-thread whose main thread still has work does not count. The page then leaves the thread at once instead of waiting for the sandbox to stop.
     */
    private function closesThread(ThreadRepository $row): bool
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);

        return $thread !== null && $this->familyWork->reasonToStayOpen($thread) === null && ! $this->familyWork->isKeptOpenAfterMerge($thread);
    }

    /**
     * What stops a merge now, empty when GitHub lets it through.
     *
     * @param  array{isDraft: bool, mergeStateStatus: string, reviewDecision: string|null, canBypass: bool, requiredApprovals: int|null, approvals: list<string>, changesRequestedBy: list<string>, checks: list<array{name: string, isFailing: bool, isRunning: bool, isRequired: bool, url: string|null}>}  $state
     * @return list<Blocker>
     */
    private function blockers(array $state): array
    {
        $failing = $this->failingChecks($state);
        $running = array_values(array_filter($state['checks'], fn (array $check): bool => $check['isRequired'] && $check['isRunning']));
        $status = $state['mergeStateStatus'];

        if (! $state['isDraft'] && ! $this->needsReview($state) && in_array($status, self::MERGEABLE, true) && $failing === [] && ($status !== 'UNSTABLE' || $running === [])) {
            return [];
        }

        $blockers = [];

        if ($state['isDraft']) {
            $blockers[] = ['kind' => 'draft', 'label' => 'Draft', 'detail' => 'This pull request is a draft.', 'fix' => null];
        }

        if ($failing !== []) {
            $names = implode(', ', array_column($failing, 'name'));
            $blockers[] = ['kind' => 'failing_check', 'label' => count($failing) === 1 ? 'A required check failed' : count($failing) . ' required checks failed', 'detail' => $names, 'fix' => 'ask_yak'];
        }

        if ($running !== []) {
            $blockers[] = ['kind' => 'other', 'label' => self::CHECKS_RUNNING, 'detail' => implode(', ', array_column($running, 'name')), 'fix' => null];
        }

        if ($status === 'DIRTY') {
            $blockers[] = ['kind' => 'conflicts', 'label' => 'Merge conflicts', 'detail' => 'The branch conflicts with the base branch.', 'fix' => 'ask_yak'];
        }

        if ($status === 'BEHIND') {
            $blockers[] = ['kind' => 'behind', 'label' => 'Branch is behind', 'detail' => 'The base branch has new commits.', 'fix' => 'update_branch'];
        }

        if ($state['changesRequestedBy'] !== []) {
            $blockers[] = ['kind' => 'missing_approval', 'label' => 'Changes requested', 'detail' => implode(', ', $state['changesRequestedBy']) . ' asked for changes', 'fix' => null];
        } elseif ($state['reviewDecision'] === 'REVIEW_REQUIRED') {
            $count = count($state['approvals']);
            $needed = $state['requiredApprovals'];
            $detail = $count === 0 ? 'No approval yet' : implode(', ', $state['approvals']) . ' approved';
            $blockers[] = ['kind' => 'missing_approval', 'label' => 'Approval needed', 'detail' => $needed === null ? $detail : "{$detail} · {$count} of {$needed} required", 'fix' => 'request_review'];
        }

        if ($blockers === []) {
            $blockers[] = ['kind' => 'other', 'label' => 'Blocked by the repository rules', 'detail' => 'GitHub will not merge this yet.', 'fix' => null];
        }

        return $blockers;
    }

    /**
     * Whether a review still stands in the way. Checked apart from GitHub's merge state, which can let a person through
     * whose role skips the rules. For a person who cannot skip them, a clean state means requested changes break no rule.
     *
     * @param  array{reviewDecision: string|null, canBypass: bool}  $state
     */
    private function needsReview(array $state): bool
    {
        return $state['reviewDecision'] === 'REVIEW_REQUIRED' || ($state['reviewDecision'] === 'CHANGES_REQUESTED' && $state['canBypass']);
    }

    /**
     * The failing checks that stop a merge: the required ones, or every failing one when no check is required (a base
     * without branch protection, where GitHub itself would merge a red pull request).
     *
     * @param  array{checks: list<array{name: string, isFailing: bool, isRunning: bool, isRequired: bool, url: string|null}>}  $state
     * @return list<array{name: string, isFailing: bool, isRunning: bool, isRequired: bool, url: string|null}>
     */
    public function failingChecks(array $state): array
    {
        $hasRequired = array_any($state['checks'], fn (array $check): bool => $check['isRequired']);

        return array_values(array_filter($state['checks'], fn (array $check): bool => $check['isFailing'] && ($check['isRequired'] || ! $hasRequired)));
    }

    /**
     * Whether a blocker stands that no rule bypass gets past: GitHub cannot merge a branch with conflicts or a draft,
     * whatever the person's role, so offering the bypass would only end in a refusal.
     *
     * @param  list<Blocker>  $blockers
     */
    private function hasUnbypassableBlocker(array $blockers): bool
    {
        return array_any($blockers, fn (array $blocker): bool => in_array($blocker['kind'], ['conflicts', 'draft'], true));
    }

    /**
     * Whether GitHub lets the pull request merge and only Yak's own failing-check rule stands in the way.
     *
     * @param  array{isDraft: bool, mergeStateStatus: string, reviewDecision: string|null, canBypass: bool, checks: list<array{name: string, isFailing: bool, isRunning: bool, isRequired: bool, url: string|null}>}  $state
     */
    private function isOnlyYaksOwnBlocker(array $state): bool
    {
        return ! $state['isDraft']
            && ! $this->needsReview($state)
            && in_array($state['mergeStateStatus'], self::MERGEABLE, true)
            && ! array_any($state['checks'], fn (array $check): bool => $check['isRequired'])
            && $this->failingChecks($state) !== [];
    }

    /**
     * @param  array{squash: bool, merge: bool, rebase: bool, deletesBranchOnMerge: bool}|null  $settings
     */
    private function method(?array $settings, User $user, ?string $requested): string
    {
        if ($requested !== null && ($settings === null || $settings[$requested])) {
            return $requested;
        }

        return RepositoryMergeSettings::defaultMethod($settings, $user) ?? 'squash';
    }

    private function bypassRole(?string $viewerPermission): string
    {
        return match ($viewerPermission) {
            'ADMIN' => 'repository admin',
            'MAINTAIN' => 'maintainer',
            default => 'your role',
        };
    }

    /**
     * @param  'merged'|'head_moved'|'blocked'|'refused'|'needs_token'  $outcome
     * @param  array{method?: string|null, branchDeleted?: bool, closesThread?: bool, headSha?: string|null, reason?: string|null, blockers?: list<Blocker>, canBypass?: bool, canMergeAnyway?: bool, bypassRole?: string|null}  $fields
     * @return MergeResult
     */
    private function result(ThreadRepository $row, string $outcome, array $fields = []): array
    {
        return [
            'outcome' => $outcome,
            'rowId' => $row->id,
            'number' => $row->pull_request_number,
            'method' => null,
            'branchDeleted' => false,
            'headSha' => null,
            'reason' => null,
            'blockers' => [],
            'canBypass' => false,
            'canMergeAnyway' => false,
            'bypassRole' => null,
            'url' => $row->pull_request_url,
            'closesThread' => false,
            ...$fields,
        ];
    }
}
