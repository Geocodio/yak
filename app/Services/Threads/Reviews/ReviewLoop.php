<?php

namespace App\Services\Threads\Reviews;

use App\Actions\EnqueuePrReview;
use App\Channels\GitHub\AppService;
use App\Enums\QueuePauseReason;
use App\Enums\RepositoryRole;
use App\Enums\ReviewFailureKind;
use App\Enums\ReviewSkipCode;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\TurnMessageKind;
use App\Http\Resources\ThreadQuestionData;
use App\Jobs\RecordThreadStatesJob;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Jobs\Threads\UpdateReviewCheckJob;
use App\Models\PendingSteeringMessage;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrReviewSkip;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\ReviewCoverage;
use App\Services\Teleport\ThreadOwnership;
use App\Services\Threads\PullRequests\ConflictFixes;
use App\Services\Threads\PullRequests\PullRequestFacts;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadTurns;
use App\Services\Walkthroughs\WalkthroughTurn;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The one place that decides the next step of the review of one pull request a thread holds: fix what the review found
 * in a turn of its own, review the new commits, wait, or stop for a person. It runs in {@see AdvanceReviewLoopJob}, under
 * a lock per pull request, and starts at most one thing. A trigger that finds a thread busy or a start refused leaves the
 * step for the next trigger; only a turn that ran and failed stops the loop.
 *
 * @phpstan-import-type ReviewItem from ReviewAddressItems
 * @phpstan-import-type ReviewRow from ThreadReviews
 *
 * @phpstan-type NextStep array{step: 'fix'|'review'|'wait'|'stop'|'none', reason: ?string, at: ?CarbonImmutable}
 */
class ReviewLoop
{
    /** The brake for a review that never ends. What ends the loop is a clean review, or findings that Yak could not fix. */
    public const MAX_ROUNDS = 8;

    /** After this many fixes that did not work, a person decides about the finding. */
    public const FIX_TRIES = 2;

    /** `ReviewWaitTip.tsx` tells people this number, so change both together. */
    public const QUIET_MINUTES = 10;

    /** How long the job that ends a round gets to start the review; past it the loop starts the review itself. */
    private const ROUND_END_MINUTES = 5;

    /** Plan statuses after which the loop does not take an item up again. */
    private const SETTLED_FINDING = ['handled', 'wont_fix', 'skipped', 'held'];

    /** While one of these holds, not even a review starts. */
    public const STOPS_THAT_HOLD_REVIEWS = ['person', 'usage_limit'];

    public function __construct(
        private readonly ReviewAddressItems $items,
        private readonly ReviewFixTurn $fixTurn,
        private readonly ThreadReviews $reviews,
        private readonly QueuedMessageRunner $runner,
    ) {}

    /**
     * Decides and starts the next step. Returns what it started (`review` or `fix`) or null.
     */
    public function advance(string $prUrl): ?string
    {
        try {
            return Cache::lock("review-loop:{$prUrl}", 600)->block(5, fn (): ?string => $this->advanceLocked($prUrl));
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /**
     * Starts a review of the pull request's head under the loop's lock, so two triggers never queue two reviews.
     *
     * @param  array<string, mixed>  $pullRequest
     * @param  bool  $isAskedByPerson  a person may have a commit read again; Yak never does that by itself
     */
    public function startReview(Repository $repository, array $pullRequest, bool $isAskedByPerson = false): ?YakTask
    {
        try {
            return Cache::lock('review-loop:' . (string) ($pullRequest['html_url'] ?? ''), 120)->block(5, fn (): ?YakTask => $this->enqueueReview($repository, $pullRequest, $isAskedByPerson));
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /**
     * A person acted: an answer, Fix it, Keep fixing or a turn they spoke for. A stop is lifted.
     *
     * @param  bool  $advances  false when the caller starts the next step itself
     * @param  bool  $restartsCount  whether Yak gets its rounds again: only Keep fixing and an answer give them. Without
     *                               them a loop that ran out of rounds stops again at once, and that is told only once
     */
    public function personActed(string $prUrl, bool $advances = true, bool $restartsCount = false): void
    {
        if ($prUrl === '') {
            return;
        }

        $rows = ThreadRepository::query()->where('pull_request_url', $prUrl)->where('role', '!=', RepositoryRole::Context->value);
        $keepsNotice = ! $restartsCount && (clone $rows)->whereIn('review_stopped_for', ['returned', 'rounds'])->exists();
        $rows->update([...($restartsCount ? ['review_rounds' => null] : []), 'review_stopped_for' => null, ...($keepsNotice ? [] : ['review_notified_for' => null]), 'review_acted_at' => now()]);

        if ($advances) {
            AdvanceReviewLoopJob::dispatch($prUrl);
        }
    }

    /**
     * A person settled an item as not to be fixed. That asks for no other fix, so a stop stays while other items are
     * open; with the last one gone there is nothing left to stop for.
     */
    public function itemDismissed(string $prUrl): void
    {
        $row = $this->rowOf($prUrl);

        if ($row !== null && $row->review_stopped_for !== null && $this->itemsToFix($row) === []) {
            $row->forceFill(['review_stopped_for' => null, 'review_notified_for' => null])->save();
        }

        AdvanceReviewLoopJob::dispatch($prUrl);
    }

    /**
     * A teammate gave new feedback, so the count starts again. A stop for another reason than the count stays a person's.
     */
    public function teammateActed(string $prUrl): void
    {
        $rows = fn () => ThreadRepository::query()->where('pull_request_url', $prUrl)->where('role', '!=', RepositoryRole::Context->value);

        $rows()->update(['review_rounds' => null]);
        $rows()->where('review_stopped_for', 'rounds')->update(['review_stopped_for' => null, 'review_notified_for' => null]);
    }

    /**
     * Whether the stop comes from the usage limit of the thread's account and is not stored yet.
     *
     * @param  NextStep  $next
     */
    public function isStoppedByUsageLimit(Thread $thread, array $next): bool
    {
        return $next['step'] === 'stop' && $next['reason'] === 'usage_limit' && $this->blockedBecause($thread) === 'usage_limit';
    }

    /** Nothing happened on the pull request since the loop exists: its head never moved, no round, no person. */
    public static function isBacklog(ThreadRepository $row): bool
    {
        return $row->pull_request_head_moved_at === null && $row->review_rounds === null && $row->review_acted_at === null;
    }

    /** A backlog pull request that Yak did not open: only a person starts it. */
    public static function isHeldBacklog(ThreadRepository $row): bool
    {
        return self::isBacklog($row) && ! $row->pull_request_opened_by_yak;
    }

    /**
     * The open row whose thread owns the pull request. Several threads can hold one pull request, and only the owner's
     * items count; without an owner the first open thread's row stands in.
     */
    public function rowOf(string $prUrl): ?ThreadRepository
    {
        return $this->rowOfEach([$prUrl])[$prUrl];
    }

    /**
     * {@see rowOf()} of several pull requests, read with the same few queries as one.
     *
     * @param  list<string>  $prUrls
     * @return array<string, ThreadRepository|null> by pull request URL
     */
    public function rowOfEach(array $prUrls): array
    {
        // MariaDB compares addresses without their case, so the rows are grouped the same way.
        $holders = ThreadRepository::query()->with(['thread' => fn ($threads) => $threads->withoutGlobalScopes()])
            ->whereIn('pull_request_url', $prUrls)->where('role', '!=', RepositoryRole::Context->value)->where('pull_request_state', 'open')
            ->orderBy('id')->get()->sortBy(fn (ThreadRepository $row): int => $row->thread?->isOpen() === true ? 0 : 1)
            ->groupBy(fn (ThreadRepository $row): string => strtolower((string) $row->pull_request_url));
        $shared = array_values(array_filter($prUrls, fn (string $prUrl): bool => $holders->get(strtolower($prUrl))?->count() > 1));
        $owners = $shared === [] ? [] : $this->reviews->ownerRootThreads($shared);
        $rowOfEach = [];

        foreach ($prUrls as $prUrl) {
            $rows = $holders->get(strtolower($prUrl), new Collection);
            $ownerId = $owners[$prUrl] ?? null;
            $rowOfEach[$prUrl] = ($ownerId === null ? null : $rows->first(fn (ThreadRepository $row): bool => $row->thread !== null && ($row->thread->root_thread_id ?? $row->thread->id) === $ownerId)) ?? $rows->first();
        }

        return $rowOfEach;
    }

    /** {@see rowOf()} by repository and number, which find the row also after a rename left the old name in its stored address. */
    public function rowOfNumber(string $repo, int $number): ?ThreadRepository
    {
        $url = ThreadRepository::query()->where('repo', $repo)->where('pull_request_number', $number)->where('pull_request_state', 'open')->latest('id')->value('pull_request_url');

        return is_string($url) ? $this->rowOf($url) : null;
    }

    /**
     * Where the pull request stands. Reads stored data only: no outside call, no write.
     *
     * @param  ReviewRow|null  $review  the review of the row when the caller has it already
     * @param  list<ReviewItem>|null  $items  {@see itemsToFix()} when the caller has it already
     * @return NextStep
     */
    public function nextStep(ThreadRepository $row, ?array $review = null, ?array $items = null): array
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $url = (string) $row->pull_request_url;

        if ($thread === null || $url === '' || $row->pull_request_state !== 'open' || $row->role === RepositoryRole::Context) {
            return self::step('none', 'closed');
        }

        if ($row->review_stopped_for !== null && ! $this->isStopOver($row, $items ??= $this->openItems($thread, $row))) {
            return self::step('stop', $row->review_stopped_for);
        }

        $review ??= $this->reviews->rowFor($thread, (int) $row->pull_request_number, $row->repo);

        if ($review === null) {
            return self::step('none');
        }

        $acted = $this->personActedSinceLastReview($row, $url);

        if ($review['state'] === 'failed') {
            $isUsageLimit = ($review['failure']['kind'] ?? null) === ReviewFailureKind::UsageLimit->value;

            if (! $acted || ($isUsageLimit && ! self::hasActedSinceReset($row, $review))) {
                return self::step('stop', $isUsageLimit ? 'usage_limit' : 'failed');
            }

            // The review a person asked for was refused, so asking again gives the same answer.
            return PrReviewSkip::query()->where('pr_url', $url)->where('head_sha', $row->pull_request_head_sha)->where('skipped_at', '>=', $row->review_acted_at)->exists()
                ? self::step('none', 'skipped')
                : self::step('review');
        }

        if ($review['state'] === 'deep_failed' && ($review['failure']['kind'] ?? null) === ReviewFailureKind::UsageLimit->value && (! $acted || ! self::hasActedSinceReset($row, $review))) {
            return self::step('stop', 'usage_limit');
        }

        if (in_array($review['state'], ['queued', 'reviewing', 'deep_running'], true)) {
            return self::step('wait', 'review_running');
        }

        if (ThreadTurns::activeTurn($thread) !== null) {
            return self::step('wait', 'turn_running');
        }

        // Until the server has finished the last fix turn, its items still count as open and its push may be unknown.
        if ($row->review_fix_run_id !== null) {
            return self::step('wait', 'finishing');
        }

        if (ConflictFixes::isActive($row)) {
            return self::step('wait', 'conflicts');
        }

        // The replies of the last fix turn go out first, and the same job then starts the review of its push.
        if (ReviewAddressRound::query()->where('pr_url', $url)->where('state', 'requested')->where('created_at', '>', now()->subMinutes(self::ROUND_END_MINUTES))->where('created_at', '>=', $this->lastReview($url)->created_at ?? '1970-01-01')->exists()) {
            return self::step('wait', 'finishing');
        }

        $items ??= $this->openItems($thread, $row);
        $pressed = $this->hasPersonInput($thread, $url, (int) $row->pull_request_number);

        if ($items !== [] || $pressed) {
            // A review of the commit from before the last fix says nothing about that fix, so the new head is reviewed first.
            if (! $pressed && $this->itemsFixedBefore($items, 1) !== [] && $this->hasReviewedBeforeFix($row, $review)) {
                return self::step('review');
            }

            // Commits since that review can hold the fix a person asked for in the thread, so they are reviewed first too.
            if (! $pressed && $this->fixableItems($row, $items) === []) {
                return $review['isBehindHead'] && ! $this->isHeadSkipped($row) ? $this->afterReviewTask($thread, $row, $url) : self::step('stop', 'returned');
            }

            if (! $pressed && (int) $row->review_rounds >= self::MAX_ROUNDS) {
                return self::step('stop', 'rounds');
            }

            $blocked = $this->blockedBecause($thread);

            return match ($blocked) {
                null => self::step('fix'),
                'usage_limit' => self::step('stop', 'usage_limit'),
                default => self::step('wait', $blocked),
            };
        }

        if ($review['reviewedSha'] === null || ! $review['isBehindHead']) {
            return self::step('none');
        }

        if ($this->isHeadSkipped($row)) {
            return self::step('none', 'skipped');
        }

        return $this->afterReviewTask($thread, $row, $url);
    }

    /**
     * The open items of the pull request, also the ones that wait for a person because their fixes did not work. Reads
     * stored data only.
     *
     * @param  list<ReviewItem>|null  $openItems  {@see ReviewAddressItems::openItemsOfEach()} when the caller has it already
     * @return list<ReviewItem>
     */
    public function itemsToFix(ThreadRepository $row, ?array $openItems = null): array
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);

        return $thread === null ? [] : $this->openItems($thread, $row, openItems: $openItems);
    }

    /**
     * The items Yak takes up by itself: all but the findings whose fixes did not work, which a person decides about.
     *
     * @param  list<ReviewItem>  $items  {@see itemsToFix()}
     * @return list<ReviewItem>
     */
    public function fixableItems(ThreadRepository $row, array $items): array
    {
        $returned = $this->returnedItems($items);

        if ($returned === []) {
            return $items;
        }

        $repeats = PrReviewFinding::repeatsOf((string) $row->pull_request_url);
        $left = array_merge($returned, ...array_map(fn (string $key): array => self::earlierKeys($key, $repeats), $returned));

        return self::withoutLoneNits(array_values(array_filter($items, fn (array $item): bool => ! in_array($item['key'], $left, true))));
    }

    /**
     * The items the next fix turn takes: what Yak takes up by itself, and what a person pressed.
     *
     * @param  list<ReviewItem>  $items  {@see itemsToFix()}
     * @return list<string> their item keys
     */
    public function nextFixKeys(Thread $thread, ThreadRepository $row, array $items): array
    {
        return array_values(array_unique([
            ...array_column($this->fixableItems($row, $items), 'key'),
            ...$this->pressedItems($thread, (string) $row->pull_request_url)->map(fn (ReviewAddressItem $item): string => $item->item_key)->all(),
        ]));
    }

    /**
     * Why a fix turn cannot start on the thread now, or null when it may.
     */
    public function blockedBecause(Thread $thread): ?string
    {
        return match (true) {
            ! $thread->isOpen() => 'closed',
            ! app(ThreadOwnership::class)->yakMayRunTurns($thread) => 'on_computer',
            ThreadTurns::activeTurn($thread) !== null => 'busy',
            $thread->queue_paused_reason !== null && $thread->queue_paused_reason !== QueuePauseReason::Decision => 'paused',
            PendingSteeringMessage::queuedRequestsFor($thread)->reorder()->exists() => 'request_waits',
            filled($thread->open_questions) || ThreadQuestionData::for($thread) !== null => 'question',
            $thread->blocked_reason === ThreadBlockReason::UsageLimit => 'usage_limit',
            in_array($thread->blocked_reason, [ThreadBlockReason::AccountInvalid, ThreadBlockReason::AccountExpired, ThreadBlockReason::WaitingForAccount], true) => 'account',
            $thread->blocked_reason === ThreadBlockReason::ServerUnreachable => 'server_unreachable',
            $thread->blocked_reason !== null || $thread->lostPrivateAccess() => 'no_push_access',
            ! $this->runner->isFree($thread) => 'busy',
            default => null,
        };
    }

    /**
     * Whether the loop works on a pull request of the thread, or waits for something that resolves by itself. The
     * walkthrough recording waits while it does. The next step on a pull request another thread owns is not its own.
     */
    public function isActive(Thread $thread): bool
    {
        return ThreadRepository::query()->where('thread_id', $thread->id)->whereNotNull('pull_request_url')
            ->where('role', '!=', RepositoryRole::Context->value)->where('pull_request_state', 'open')->get()
            ->contains(function (ThreadRepository $row) use ($thread): bool {
                $review = $this->reviews->rowFor($thread, (int) $row->pull_request_number, $row->repo);
                $isStartedElsewhere = self::isHeldBacklog($row) || ($review !== null && ! $review['isPrimary']);

                return in_array($this->nextStep($row, $review)['step'], $isStartedElsewhere ? ['wait'] : ['fix', 'review', 'wait'], true);
            });
    }

    /**
     * Whether the turn is a fix turn the loop started: its prompt is Yak's own and carries the address intent.
     */
    public static function isFixTurn(?TaskRun $run): bool
    {
        return $run !== null && ThreadTurnMessage::query()
            ->where('task_run_id', $run->id)
            ->where('kind', TurnMessageKind::Prompt)
            ->where('source', 'system')
            ->where('intent', ReviewAddressFlow::INTENT_ADDRESS)
            ->exists();
    }

    /**
     * A review task of a pull request ended, or its deep review is held: the open findings are the loop's to fix.
     */
    public function reviewEnded(YakTask $review): void
    {
        rescue(fn () => app(ReviewAddressRounds::class)->reviewEnded($review));

        if ((string) $review->pr_url !== '') {
            AdvanceReviewLoopJob::dispatch((string) $review->pr_url);
        }
    }

    /**
     * A turn of the thread ended: a fix turn is finished by the server, a turn a person spoke for counts as their
     * action, and the loop looks at every pull request the thread holds again. An ordinary message never starts a
     * review that stopped; a person asks for that.
     */
    public function afterTurn(Thread $thread, TaskRun $run): void
    {
        $urls = ThreadRepository::query()->where('thread_id', $thread->id)->whereNotNull('pull_request_url')
            ->where('role', '!=', RepositoryRole::Context->value)->pluck('pull_request_url')->all();

        if ($urls === []) {
            return;
        }

        if (self::isFixTurn($run)) {
            $this->fixTurn->afterTurn($run);

            return;
        }

        $isPersonsTurn = ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->whereNotNull('author_user_id')->exists()
            // Text that Claude wrote carries the person it is for, who did not act.
            && ! ThreadTurnMessage::query()->where('task_run_id', $run->id)->whereIn('source', [PendingSteeringMessage::STACK_SOURCE, PendingSteeringMessage::AGENT_SOURCE])->exists();

        // A message that the thread resumes after a usage limit is no Continue either.
        $limited = ThreadRepository::query()->where('thread_id', $thread->id)->where('review_stopped_for', 'usage_limit')->pluck('pull_request_url')->all();

        foreach ($urls as $url) {
            $isPersonsTurn && ! in_array($url, $limited, true) && ! $this->hasFailedReview((string) $url) ? $this->personActed((string) $url) : AdvanceReviewLoopJob::dispatch((string) $url);
        }
    }

    private function advanceLocked(string $prUrl): ?string
    {
        $row = $this->rowOf($prUrl);

        if ($row === null) {
            return null;
        }

        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $this->liftStopThatIsOver($row);

        if ($thread !== null) {
            app(ReviewQuestionCards::class)->withdrawSettled($thread);
        }

        $next = $this->nextStep($row);

        // Commits that only merge the default branch need no review, so the pull request does not wait for one.
        if (($next['step'] === 'review' || $next['reason'] === 'quiet') && $this->isHeadCovered($row)) {
            $next = $this->nextStep($row);
        }

        rescue(fn () => UpdateReviewCheckJob::dispatchWhenChanged($row));

        // Past a stop, a later one is news again.
        $told = explode(',', (string) $row->review_notified_for);

        if (in_array($next['step'], ['fix', 'review', 'none'], true) && in_array('stuck', $told, true)) {
            $row->forceFill(['review_notified_for' => implode(',', array_diff($told, ['stuck'])) ?: null])->save();
        }

        // The thread itself goes on after the reset; the loop waits for a person, so its stop is stored.
        if ($next['step'] === 'stop' && (in_array($next['reason'], ['rounds', 'returned'], true) || ($thread !== null && $this->isStoppedByUsageLimit($thread, $next)))) {
            $row->forceFill(['review_stopped_for' => $next['reason']])->save();
        }

        rescue(fn () => app(ReviewLoopNotices::class)->send($row));

        if (in_array($next['step'], ['none', 'stop'], true)) {
            // A clean review ends the count: what a later push brings gets rounds of its own.
            if ($next === self::step('none') && $row->review_rounds !== null && $this->reviews->openFindings($prUrl)->every(fn (PrReviewFinding $finding): bool => $finding->isNit()) && $this->lastReview($prUrl)?->covers($row->pull_request_head_sha)) {
                $row->forceFill(['review_rounds' => null])->save();
            }

            $this->recordWhenLoopEnds($thread);
            // A loop that ends may change no row, and the sidebar held every thread with the pull request back while it ran.
            ReviewWork::forget($prUrl);
            ThreadRepository::query()->where('pull_request_url', $prUrl)->pluck('thread_id')->unique()
                ->each(fn (int $threadId) => RecordThreadStatesJob::dispatchFor($threadId));

            return null;
        }

        if (self::isHeldBacklog($row)) {
            return null;
        }

        return match ($next['step']) {
            'fix' => $this->startFix($row, $thread),
            'review' => $this->startReviewOf($row),
            default => null,
        };
    }

    /**
     * Whether a stored stop has nothing left to stop for, so there is nothing for a person to do. A stop by a person or by the
     * usage limit also holds back the review of new commits, so it ends only once the head is reviewed.
     *
     * @param  list<ReviewItem>  $items
     */
    private function isStopSettled(ThreadRepository $row, array $items): bool
    {
        $url = (string) $row->pull_request_url;

        if ($items !== []) {
            return false;
        }

        if (in_array($row->review_stopped_for, self::STOPS_THAT_HOLD_REVIEWS, true)) {
            return ! $this->hasFailedReview($url) && $this->lastReview($url)?->covers($row->pull_request_head_sha) === true;
        }

        // When only the deep part of a review failed, the fast review was posted and stands.
        return ! $this->hasFailedReview($url) || $this->lastReview($url)?->yak_task_id === $this->lastReviewTask($url)?->id;
    }

    /**
     * Whether a stored stop no longer holds: it is settled, or it was about items Yak could not fix and there is
     * something else to fix now, such as new feedback.
     *
     * @param  list<ReviewItem>  $items
     */
    private function isStopOver(ThreadRepository $row, array $items): bool
    {
        return $this->isStopSettled($row, $items)
            || (in_array($row->review_stopped_for, ['returned', 'rounds'], true) && (int) $row->review_rounds < self::MAX_ROUNDS && $this->fixableItems($row, $items) !== []);
    }

    /**
     * @param  ReviewRow  $review
     */
    private function hasReviewedBeforeFix(ThreadRepository $row, array $review): bool
    {
        $url = (string) $row->pull_request_url;

        return $review['isBehindHead'] && $this->lastReview($url)?->covers($row->review_fix_base_sha) === true
            && ! $this->isHeadSkipped($row);
    }

    private function isHeadSkipped(ThreadRepository $row): bool
    {
        return PrReviewSkip::query()->where('pr_url', $row->pull_request_url)->where('head_sha', $row->pull_request_head_sha)->exists();
    }

    private function liftStopThatIsOver(ThreadRepository $row): void
    {
        if ($row->review_stopped_for === null || ! $this->isStopOver($row, $this->itemsToFix($row))) {
            return;
        }

        $row->forceFill(['review_stopped_for' => null, 'review_notified_for' => null])->save();
    }

    private function startFix(ThreadRepository $row, ?Thread $thread): ?string
    {
        if ($thread === null) {
            return null;
        }

        // The stored head can be behind GitHub, and what Yak may approve depends on where the turn starts.
        $head = $this->openPullRequest($row)['head']['sha'] ?? null;

        if ($head === null) {
            return null;
        }

        $url = (string) $row->pull_request_url;
        $items = $this->fixableItems($row, $this->openItems($thread, $row, mayLookUp: true));
        $rounds = (int) $row->review_rounds;
        $isPressed = $this->hasPersonInput($thread, $url, (int) $row->pull_request_number);

        if ($items === [] && ! $isPressed) {
            return null;
        }

        // The round counts before the turn starts, and goes back only when no turn did.
        $row->forceFill(['review_rounds' => $rounds + 1])->save();
        $run = $this->fixTurn->start($row, $items, (string) $head);

        if ($run === null) {
            $row->forceFill(['review_rounds' => $rounds === 0 ? null : $rounds])->save();

            return null;
        }

        return 'fix';
    }

    private function startReviewOf(ThreadRepository $row): ?string
    {
        $repository = Repository::query()->where('slug', $row->repo)->first();

        if ($repository === null) {
            return null;
        }

        $pullRequest = $this->openPullRequest($row);

        // The stored head was behind GitHub and the last review covers the real one: nothing is new.
        if ($pullRequest !== null && $this->lastReview((string) $row->pull_request_url)?->covers($pullRequest['head']['sha']) === true && ! $this->hasFailedReview((string) $row->pull_request_url)) {
            return null;
        }

        return $pullRequest === null || $this->enqueueReview($repository, $pullRequest) === null ? null : 'review';
    }

    /**
     * Queues the review. A head Yak must not review is recorded as skipped, so the loop does not ask again for it; a
     * draft is reviewed once a person asked.
     *
     * @param  array<string, mixed>  $pullRequest
     */
    private function enqueueReview(Repository $repository, array $pullRequest, bool $isAskedByPerson = false): ?YakTask
    {
        if (! $isAskedByPerson && app(ReviewCoverage::class)->coversHead($repository, $pullRequest)) {
            return null;
        }

        $enqueue = app(EnqueuePrReview::class);
        $bypass = ReviewSkipCode::tryFrom((string) ThreadRepository::query()->where('pull_request_url', (string) ($pullRequest['html_url'] ?? ''))->whereNotNull('review_bypass')->value('review_bypass'));
        $task = $enqueue->dispatchReReview($repository, $pullRequest, $bypass);

        if ($task === null && ($code = $enqueue->skipCodeUnless($repository, $pullRequest, $bypass)) !== null) {
            $enqueue->recordSkip($repository, $pullRequest, $code);
        }

        return $task;
    }

    /**
     * The pull request as GitHub has it now, or null when it is no longer open. Its facts are stored, so a missed
     * webhook does not leave the loop on an old head.
     *
     * @return array<string, mixed>|null
     */
    private function openPullRequest(ThreadRepository $row): ?array
    {
        $pullRequest = app(AppService::class)->getPullRequestOrFail((int) config('yak.channels.github.installation_id'), Repository::githubNameFor($row->repo), (int) $row->pull_request_number);

        if ($pullRequest === null || ($pullRequest['state'] ?? null) !== 'open' || ! isset($pullRequest['head']['sha'])) {
            return null;
        }

        app(PullRequestFacts::class)->recordPullRequest($pullRequest, Repository::githubNameFor($row->repo));

        return $pullRequest;
    }

    private function isHeadCovered(ThreadRepository $row): bool
    {
        $repository = Repository::query()->where('slug', $row->repo)->first();
        $pullRequest = $repository === null ? null : $this->openPullRequest($row);

        return $repository !== null && $pullRequest !== null && app(ReviewCoverage::class)->coversHead($repository, $pullRequest);
    }

    private function lastReview(string $url): ?PrReview
    {
        return PrReview::query()->withoutGlobalScopes()->where('pr_url', $url)->whereNull('dismissed_at')->latest('id')->first();
    }

    private function hasFailedReview(string $url): bool
    {
        return $this->lastReviewTask($url)?->status === TaskStatus::Failed;
    }

    private function lastReviewTask(string $url): ?YakTask
    {
        return YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::Review)->where('pr_url', $url)->latest('id')->first();
    }

    /**
     * A review that stopped on the usage limit goes on only when a person asks after the reset, so a reset never starts
     * every stopped review at once.
     *
     * @param  ReviewRow  $review
     */
    private static function hasActedSinceReset(ThreadRepository $row, array $review): bool
    {
        $resetsAt = $review['failure']['resetsAt'] ?? null;

        return $resetsAt === null || $row->review_acted_at?->greaterThanOrEqualTo(CarbonImmutable::parse($resetsAt)) === true;
    }

    /**
     * The loop has nothing left to do: a recording that waited for it starts now.
     */
    private function recordWhenLoopEnds(?Thread $thread): void
    {
        if ($thread === null || $thread->walkthrough_requested_at === null) {
            return;
        }

        rescue(fn () => app(WalkthroughTurn::class)->startAfterPullRequest($thread));
    }

    /**
     * The review step, now or after the quiet period. A review follows a fix turn's push at once; commits a person
     * pushed wait until nothing happened on the thread for ten minutes.
     *
     * @return NextStep
     */
    private function afterReviewTask(Thread $thread, ThreadRepository $row, string $url): array
    {
        $lastReview = $this->lastReview($url);
        $hasFixPush = $lastReview !== null && ReviewAddressRound::query()->where('pr_url', $url)->where('created_at', '>=', $lastReview->created_at)->exists();

        if ($hasFixPush) {
            return self::step('review');
        }

        $runIds = TaskRun::query()->where('thread_id', $thread->id)->pluck('id');
        $moments = array_filter([
            $row->pull_request_head_moved_at,
            TaskRun::query()->where('thread_id', $thread->id)->max('finished_at'),
            ThreadTurnMessage::query()->whereIn('task_run_id', $runIds)->whereNotNull('author_user_id')->max('created_at'),
        ]);
        $quietAt = CarbonImmutable::createFromTimestamp(max([0, ...array_map(fn ($moment): int => CarbonImmutable::parse($moment)->getTimestamp(), $moments)]))->addMinutes(self::QUIET_MINUTES);

        return now()->lessThan($quietAt) ? self::step('wait', 'quiet', $quietAt) : self::step('review');
    }

    /**
     * A person pressed something after the review task that stopped, so the loop goes on.
     */
    private function personActedSinceLastReview(ThreadRepository $row, string $url): bool
    {
        if ($row->review_acted_at === null) {
            return false;
        }

        $task = YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::Review)->where('pr_url', $url)->where('status', TaskStatus::Failed)->latest('id')->first();

        return $task === null || $task->updated_at === null || $row->review_acted_at->greaterThan($task->updated_at);
    }

    /**
     * The open items of the pull request that a fix turn may take: not one that is settled, taken off the plan,
     * answered with "don't fix", waiting on an open question, or fixed by a push no review has looked at yet.
     *
     * @param  bool  $mayLookUp  whether GitHub may be asked if a teammate may still start Yak; a page never may
     * @param  list<ReviewItem>|null  $openItems  the open items of the pull request when the caller has them already
     * @return list<ReviewItem>
     */
    private function openItems(Thread $thread, ThreadRepository $row, bool $mayLookUp = false, ?array $openItems = null): array
    {
        $url = (string) $row->pull_request_url;
        $items = $openItems ?? array_values(array_filter($this->items->openItems($thread, (int) $row->pull_request_number, $mayLookUp), fn (array $item): bool => $item['pr']['url'] === $url));

        if ($items === []) {
            return [];
        }

        // The last word on an item counts: an older row must not hide a finding that is open again.
        $left = ReviewAddressItem::lastWords($url)->filter(fn (ReviewAddressItem $item): bool => $item->taken_off_by_user_id !== null
            || in_array($item->status, $item->kind === ReviewAddressItem::KIND_FINDING ? self::SETTLED_FINDING : ['skipped', 'held'], true))->keys()->all();
        $lastReview = $this->lastReview($url);

        if ($lastReview !== null && ! $lastReview->covers($row->pull_request_head_sha)) {
            array_push($left, ...ReviewAddressItem::query()->where('pr_url', $url)->where('kind', ReviewAddressItem::KIND_FINDING)->where('status', 'fixed')->where('created_at', '>=', $lastReview->created_at)->pluck('item_key')->all());
        }

        $asked = ReviewQuestionCards::waitingItemKeys($thread->id);
        $repeats = $asked === [] && $left === [] ? [] : PrReviewFinding::repeatsOf($url);
        // What settles a finding also settles the earlier ones that raised the same problem.
        array_push($left, ...array_merge(...array_map(fn (string $key): array => self::earlierKeys($key, $repeats), $left)));

        // A finding that raises an asked one again waits for the same answer.
        $open = array_values(array_filter($items, fn (array $item): bool => ! in_array($item['key'], [...$left, ...$asked], true)
            && array_intersect(self::earlierKeys($item['key'], $repeats), $asked) === []));

        return self::withoutLoneNits($open);
    }

    /**
     * Nits are fixed only beside a must-fix or a should-fix: alone they start nothing and hold nothing back.
     *
     * @param  list<ReviewItem>  $items
     * @return list<ReviewItem>
     */
    private static function withoutLoneNits(array $items): array
    {
        return array_any($items, fn (array $item): bool => in_array($item['severity'], ['must_fix', 'should_fix'], true))
            ? $items
            : array_values(array_filter($items, fn (array $item): bool => ! ReviewAddressItems::isNit($item)));
    }

    /**
     * The item keys of the findings that raised the same problem before.
     *
     * @param  array<int, int>  $repeats
     * @return list<string>
     */
    private static function earlierKeys(string $key, array $repeats): array
    {
        return str_starts_with($key, 'finding:') ? array_map(fn (int $id): string => "finding:{$id}", PrReviewFinding::earlierIds((int) substr($key, 8), $repeats)) : [];
    }

    /**
     * The items a stop is about, one per problem, without what a running turn has already taken up.
     *
     * @param  list<ReviewItem>  $items
     * @return list<ReviewItem>
     */
    public function stoppedItems(ThreadRepository $row, array $items): array
    {
        $url = (string) $row->pull_request_url;
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $turn = $items === [] || $thread === null ? null : ThreadTurns::activeTurn($thread);
        $repeats = $items === [] ? [] : PrReviewFinding::repeatsOf($url);
        $takenUp = $turn === null ? [] : ReviewAddressItem::query()->where('task_run_id', $turn->id)->where('pr_url', $url)->whereIn('status', ['fixing', 'fixed'])->pluck('item_key')->all();
        $raisedAgain = array_merge(...array_map(fn (array $item): array => self::earlierKeys($item['key'], $repeats), $items));

        return array_values(array_filter($items, fn (array $item): bool => ! ReviewAddressItems::isNit($item) && ! in_array($item['key'], [...$takenUp, ...$raisedAgain], true)));
    }

    /**
     * Whether a person pressed something for the next fix turn or answered a question it has not yet been told about.
     * Neither waits for the round count.
     */
    private function hasPersonInput(Thread $thread, string $url, int $number): bool
    {
        return $this->pressedItems($thread, $url)->isNotEmpty() || app(ReviewQuestionCards::class)->hasUndelivered($thread, $number);
    }

    /**
     * What people pressed: rows that wait for the next fix turn.
     *
     * @return Collection<int, ReviewAddressItem>
     */
    public function pressedItems(Thread $thread, string $url): Collection
    {
        return ReviewAddressItem::query()->where('thread_id', $thread->id)->where('pr_url', $url)->whereNull('task_run_id')->whereNotNull('request')->where('status', 'queued')->get();
    }

    /**
     * The open findings that a review still found after {@see FIX_TRIES} fixes.
     *
     * @param  list<ReviewItem>  $items
     * @return list<string> their item keys
     */
    public function returnedItems(array $items): array
    {
        return $this->itemsFixedBefore($items, self::FIX_TRIES);
    }

    /**
     * @param  list<ReviewItem>  $items
     * @return list<string> the item keys of the open findings with at least this many fixes
     */
    private function itemsFixedBefore(array $items, int $fixes): array
    {
        $keys = array_values(array_map(fn (array $item): string => $item['key'], array_filter($items, fn (array $item): bool => $item['kind'] === ReviewAddressItem::KIND_FINDING && ! ReviewAddressItems::isNit($item))));

        return $keys === [] ? [] : array_keys(array_filter(ReviewAddressItem::fixesOf($items[0]['pr']['url'], $keys), fn (Collection $earlier): bool => $earlier->count() >= $fixes));
    }

    /**
     * @param  'fix'|'review'|'wait'|'stop'|'none'  $step
     * @return NextStep
     */
    private static function step(string $step, ?string $reason = null, ?CarbonImmutable $at = null): array
    {
        return ['step' => $step, 'reason' => $reason, 'at' => $at];
    }
}
