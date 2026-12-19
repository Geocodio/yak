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
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Jobs\Threads\UpdateReviewCheckJob;
use App\Models\PendingSteeringMessage;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrReviewSkip;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Teleport\ThreadOwnership;
use App\Services\Threads\PullRequests\ConflictFixes;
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
    public const MAX_ROUNDS = 3;

    public const QUIET_MINUTES = 10;

    /** Plan statuses after which the loop does not take an item up again. */
    private const SETTLED_FINDING = ['handled', 'wont_fix', 'skipped', 'held'];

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
     */
    public function startReview(Repository $repository, array $pullRequest): ?YakTask
    {
        try {
            return Cache::lock('review-loop:' . (string) ($pullRequest['html_url'] ?? ''), 120)->block(5, fn (): ?YakTask => $this->enqueueReview($repository, $pullRequest));
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /**
     * A person acted: an answer, Fix it, Try again, Continue or a turn they spoke for. The count starts again and a
     * stop is lifted.
     *
     * @param  bool  $advances  false when the caller starts the next step itself
     */
    public function personActed(string $prUrl, bool $advances = true): void
    {
        if ($prUrl === '') {
            return;
        }

        ThreadRepository::query()->where('pull_request_url', $prUrl)->where('role', '!=', RepositoryRole::Context->value)
            ->update(['review_rounds' => null, 'review_stopped_for' => null, 'review_notified_for' => null, 'review_acted_at' => now()]);

        if ($advances) {
            AdvanceReviewLoopJob::dispatch($prUrl);
        }
    }

    /**
     * Where the pull request stands. Reads stored data only: no outside call, no write.
     *
     * @return NextStep
     */
    public function nextStep(ThreadRepository $row): array
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $url = (string) $row->pull_request_url;

        if ($thread === null || $url === '' || $row->pull_request_state !== 'open' || $row->role === RepositoryRole::Context) {
            return self::step('none', 'closed');
        }

        if ($row->review_stopped_for !== null) {
            return self::step('stop', $row->review_stopped_for);
        }

        $review = $this->reviews->rowFor($thread, (int) $row->pull_request_number, $row->repo);

        if ($review === null) {
            return self::step('none');
        }

        $acted = $this->personActedSinceLastReview($row, $url);

        if ($review['state'] === 'failed') {
            $isUsageLimit = ($review['failure']['kind'] ?? null) === ReviewFailureKind::UsageLimit->value;

            if (! $acted || ($isUsageLimit && self::isBeforeReset($review))) {
                return self::step('stop', $isUsageLimit ? 'usage_limit' : 'failed');
            }

            return self::step('review');
        }

        if ($review['state'] === 'deep_failed' && ($review['failure']['kind'] ?? null) === ReviewFailureKind::UsageLimit->value && (! $acted || self::isBeforeReset($review))) {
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

        $items = $this->openItems($thread, $url, (int) $row->pull_request_number);
        $pressed = $this->hasPersonInput($thread, $url, (int) $row->pull_request_number);

        if ($items !== [] || $pressed) {
            if ($this->hasReturned($items)) {
                return self::step('stop', 'returned');
            }

            if (! $pressed && (int) $row->review_rounds >= self::MAX_ROUNDS) {
                return self::step('stop', 'rounds');
            }

            return ($blocked = $this->blockedBecause($thread)) !== null ? self::step('wait', $blocked) : self::step('fix');
        }

        if ($review['reviewedSha'] === null || ! $review['isBehindHead']) {
            return self::step('none');
        }

        if (PrReviewSkip::query()->where('pr_url', $url)->where('head_sha', $row->pull_request_head_sha)->exists()) {
            return self::step('none', 'skipped');
        }

        return $this->afterReviewTask($thread, $row, $url);
    }

    /**
     * The items a fix turn would take on the pull request now. Reads stored data only.
     *
     * @return list<ReviewItem>
     */
    public function itemsToFix(ThreadRepository $row): array
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);

        return $thread === null ? [] : $this->openItems($thread, (string) $row->pull_request_url, (int) $row->pull_request_number);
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
            in_array($thread->blocked_reason, [ThreadBlockReason::UsageLimit, ThreadBlockReason::AccountInvalid, ThreadBlockReason::AccountExpired, ThreadBlockReason::WaitingForAccount], true) => 'account',
            $thread->blocked_reason !== null || $thread->lostPrivateAccess() => 'no_push_access',
            ! $this->runner->isFree($thread) => 'busy',
            default => null,
        };
    }

    /**
     * Whether the loop works on a pull request of the thread, or waits for something that resolves by itself. The
     * walkthrough recording waits while it does.
     */
    public function isActive(Thread $thread): bool
    {
        return ThreadRepository::query()->where('thread_id', $thread->id)->whereNotNull('pull_request_url')
            ->where('role', '!=', RepositoryRole::Context->value)->where('pull_request_state', 'open')->get()
            ->contains(fn (ThreadRepository $row): bool => in_array($this->nextStep($row)['step'], ['fix', 'review', 'wait'], true));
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
     * action, and the loop looks at every pull request the thread holds again.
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

        $isPersonsTurn = ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->whereNotNull('author_user_id')->exists();

        foreach ($urls as $url) {
            $isPersonsTurn ? $this->personActed((string) $url) : AdvanceReviewLoopJob::dispatch((string) $url);
        }
    }

    private function advanceLocked(string $prUrl): ?string
    {
        $row = ThreadRepository::query()->where('pull_request_url', $prUrl)->where('role', '!=', RepositoryRole::Context->value)->where('pull_request_state', 'open')->orderBy('id')->first();

        if ($row === null) {
            return null;
        }

        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $next = $this->nextStep($row);
        rescue(fn () => UpdateReviewCheckJob::dispatchWhenChanged($row));

        if ($next['step'] === 'stop' && in_array($next['reason'], ['rounds', 'returned'], true)) {
            $row->forceFill(['review_stopped_for' => $next['reason']])->save();
        }

        rescue(fn () => app(ReviewLoopNotices::class)->send($row));

        if (in_array($next['step'], ['none', 'stop'], true)) {
            $this->recordWhenLoopEnds($thread);

            return null;
        }

        return match ($next['step']) {
            'fix' => $this->startFix($row, $thread),
            'review' => $this->startReviewOf($row),
            default => null,
        };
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
        $items = $this->openItems($thread, $url, (int) $row->pull_request_number, mayLookUp: true);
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

        return $pullRequest === null || $this->enqueueReview($repository, $pullRequest) === null ? null : 'review';
    }

    /**
     * Queues the review. A head Yak must not review is recorded as skipped, so the loop does not ask again for it; a
     * draft is reviewed once a person asked.
     *
     * @param  array<string, mixed>  $pullRequest
     */
    private function enqueueReview(Repository $repository, array $pullRequest): ?YakTask
    {
        $enqueue = app(EnqueuePrReview::class);
        $bypass = ReviewSkipCode::tryFrom((string) ThreadRepository::query()->where('pull_request_url', (string) ($pullRequest['html_url'] ?? ''))->whereNotNull('review_bypass')->value('review_bypass'));
        $task = $enqueue->dispatchReReview($repository, $pullRequest, $bypass);

        if ($task === null && ($code = $enqueue->skipCodeUnless($repository, $pullRequest, $bypass)) !== null) {
            $enqueue->recordSkip($repository, $pullRequest, $code);
        }

        return $task;
    }

    /**
     * The pull request as GitHub has it now, or null when it is no longer open.
     *
     * @return array<string, mixed>|null
     */
    private function openPullRequest(ThreadRepository $row): ?array
    {
        $pullRequest = app(AppService::class)->getPullRequestOrFail((int) config('yak.channels.github.installation_id'), Repository::githubNameFor($row->repo), (int) $row->pull_request_number);

        return $pullRequest === null || ($pullRequest['state'] ?? null) !== 'open' || ! isset($pullRequest['head']['sha']) ? null : $pullRequest;
    }

    /**
     * @param  ReviewRow  $review
     */
    private static function isBeforeReset(array $review): bool
    {
        $resetsAt = $review['failure']['resetsAt'] ?? null;

        return $resetsAt !== null && now()->lessThan(CarbonImmutable::parse($resetsAt));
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
        $lastReview = PrReview::query()->withoutGlobalScopes()->where('pr_url', $url)->whereNull('dismissed_at')->latest('id')->first();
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
     * answered with "don't fix", or waiting on an open question.
     *
     * @param  bool  $mayLookUp  whether GitHub may be asked if a teammate may still start Yak; a page never may
     * @return list<ReviewItem>
     */
    private function openItems(Thread $thread, string $url, int $number, bool $mayLookUp = false): array
    {
        $items = array_values(array_filter($this->items->openItems($thread, $number, $mayLookUp), fn (array $item): bool => $item['pr']['url'] === $url));

        if ($items === []) {
            return [];
        }

        $left = ReviewAddressItem::query()->where('pr_url', $url)->where(fn ($query) => $query
            ->whereNotNull('taken_off_by_user_id')
            ->orWhere(fn ($settled) => $settled->where('kind', ReviewAddressItem::KIND_FINDING)->whereIn('status', self::SETTLED_FINDING))
            ->orWhereIn('status', ['skipped', 'held']))->pluck('item_key')->all();
        $asked = [];

        foreach (ReviewQuestionCard::query()->where('thread_id', $thread->id)->where('state', 'open')->get() as $card) {
            foreach ($card->currentSteps() as $step) {
                if (($step['itemKey'] ?? null) !== null && ($step['sentAt'] ?? null) === null) {
                    $asked[] = $step['itemKey'];
                }
            }
        }

        return array_values(array_filter($items, fn (array $item): bool => ! in_array($item['key'], [...$left, ...$asked], true)));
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
     * What people pressed Fix it on: rows that wait for the next fix turn.
     *
     * @return Collection<int, ReviewAddressItem>
     */
    private function pressedItems(Thread $thread, string $url): Collection
    {
        return ReviewAddressItem::query()->where('thread_id', $thread->id)->where('pr_url', $url)->whereNull('task_run_id')->whereNotNull('request')->where('status', 'queued')->get();
    }

    /**
     * Whether an open finding raises again one that an earlier fix turn marked fixed.
     *
     * @param  list<ReviewItem>  $items
     */
    private function hasReturned(array $items): bool
    {
        $ids = array_map(fn (array $item): int => (int) substr($item['key'], 8), array_filter($items, fn (array $item): bool => $item['kind'] === ReviewAddressItem::KIND_FINDING));

        if ($ids === []) {
            return false;
        }

        $earlier = PrReviewFinding::query()->whereIn('id', $ids)->whereNotNull('repeats_finding_id')->pluck('repeats_finding_id')->map(fn ($id): string => "finding:{$id}")->all();

        return $earlier !== [] && ReviewAddressItem::query()->whereIn('item_key', $earlier)->where('status', 'fixed')->exists();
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
