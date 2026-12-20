<?php

namespace App\Http\Resources;

use App\Models\PrReviewFinding;
use App\Models\ReviewAddressItem;
use App\Models\ReviewQuestionCard;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Collection;

/**
 * Where the review of one pull request stands, decided once for every surface: the header pill, the bar above the
 * message box, the Review tab, the GitHub check and the notifications. The first match wins, in the order of the
 * review loop's design. Built from stored data alone. The array shape is the source of truth for `ReviewStatus` in
 * `resources/js/threads/reviewStatus.ts`, which only words it.
 *
 * `tone` is `idle` (not reviewed), `work` (Yak), `you` (a person's turn) or `good`. A blocker's `kind` is `checks`,
 * `conflict`, `teammate`, `approval` or `checks_running`.
 *
 * @phpstan-import-type ReviewRow from ThreadReviews
 *
 * @phpstan-type ReviewStatusCounts array{done: int, total: int, questions: int, stuck: int, replies: int, toFix: int, newCommits: int, round: int}
 * @phpstan-type ReviewStatus array{key: string, tone: 'idle'|'work'|'you'|'good', counts: ReviewStatusCounts, at: ?string, reason: ?string, blockers: list<array{kind: 'checks'|'conflict'|'teammate'|'approval'|'checks_running', name: ?string}>, hasOpenQuestion: bool}
 */
final class ReviewStatusData
{
    private const TONES = [
        'merged' => 'idle', 'closed' => 'idle', 'off' => 'idle', 'skipped' => 'idle', 'unreviewed_commits' => 'idle', 'not_reviewed' => 'idle',
        'reviewing' => 'work', 'resolving' => 'work', 'fixing' => 'work', 'checking' => 'work', 'deep_waiting' => 'work',
        'paused' => 'you', 'failed' => 'you', 'needs_you' => 'you', 'reply' => 'you', 'blocked' => 'you',
        'ready' => 'good', 'reviewed' => 'good',
    ];

    private const BLOCKED_REASONS = [
        'closed' => 'The thread is closed',
        'account' => 'Waits for a Claude account',
        'on_computer' => 'The thread runs on a computer',
        'no_push_access' => 'Yak cannot push',
        'paused' => 'The queue is paused',
        'question' => 'The thread waits for an answer',
        'person' => 'Stopped by a person',
    ];

    /** The reason in a thread that holds the pull request while another one works on it; `reviewStatus.ts` reads it. */
    private const ELSEWHERE = 'In another thread';

    private const SETTLED = ['fixed', 'handled', 'skipped', 'wont_fix', 'held'];

    /**
     * A pull request has one status, also when several threads hold it: that of the thread the review loop works in.
     *
     * @param  ReviewRow|null  $review  the row of the pull request when the caller has it already
     * @return ReviewStatus
     */
    public static function for(ThreadRepository $row, ?array $review = null): array
    {
        $owner = $row->pull_request_state === 'open' ? app(ReviewLoop::class)->rowOf((string) $row->pull_request_url) : null;

        if ($owner !== null && $owner->id !== $row->id) {
            $status = self::ofRow($owner);

            // A main thread and its sub-threads act on each other's pull requests, so to them it is no other thread.
            $roots = Thread::query()->withoutGlobalScopes()->whereIn('id', [$owner->thread_id, $row->thread_id])->get()->map(fn (Thread $thread): int => $thread->root_thread_id ?? $thread->id)->unique();

            return in_array($status['tone'], ['work', 'you'], true) && $roots->count() > 1 ? [...$status, 'reason' => self::ELSEWHERE] : $status;
        }

        return self::ofRow($row, $review);
    }

    /**
     * @param  ReviewRow|null  $review
     * @return ReviewStatus
     */
    private static function ofRow(ThreadRepository $row, ?array $review = null): array
    {
        $review ??= app(ThreadReviews::class)->forPullRequestRows(new Collection([$row]))[0] ?? null;
        if ($row->pull_request_state === 'merged' || $row->pull_request_state === 'closed') {
            return self::make((string) $row->pull_request_state, self::counts($row));
        }

        if ($review === null || in_array($review['state'], ['off', 'skipped'], true)) {
            return self::make($review['state'] ?? 'off', self::counts($row), reason: $review['skip']['reason'] ?? null);
        }

        $loop = app(ReviewLoop::class);
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $items = $loop->itemsToFix($row);
        $next = $loop->nextStep($row, $review, $items);
        $counts = self::counts($row, $review, $items);
        $hasOpenQuestion = $counts['questions'] > 0;
        $resetsAt = $review['failure']['resetsAt'] ?? null;
        $reason = $next['reason'];
        $make = fn (string $key, ?string $at = null, ?string $why = null) => self::make($key, $counts, $at, $why, [], $hasOpenQuestion);

        if ($next['step'] === 'stop') {
            return match (true) {
                $reason === 'usage_limit' => $make('paused', $resetsAt),
                $reason === 'person' => $make('blocked', why: self::BLOCKED_REASONS['person']),
                $review['state'] === 'failed' => $make('failed'),
                default => $make('needs_you'),
            };
        }

        // Nobody starts these by themselves, so the page offers the start instead of saying that Yak works.
        if (in_array($next['step'], ['fix', 'review'], true) && ReviewLoop::isHeldBacklog($row)) {
            return self::settled($row, $review, $counts, null);
        }

        if ($next['step'] === 'review' || ($next['step'] === 'wait' && $reason === 'review_running')) {
            return $make('reviewing');
        }

        if ($next['step'] === 'wait') {
            $special = match ($reason) {
                'conflicts' => $make('resolving'),
                'finishing' => $make('checking'),
                // Open findings are fixed after a person's turn too, so a waiting merge must not read them as settled.
                'turn_running' => $thread !== null && (ReviewLoop::isFixTurn(ThreadTurns::activeTurn($thread)) || ($items !== [] && ! ReviewLoop::isHeldBacklog($row))) ? $make('fixing') : null,
                'request_waits' => $make('fixing', why: 'After your message'),
                'busy' => $make('fixing'),
                'question' => $hasOpenQuestion ? $make('needs_you') : $make('blocked', why: self::BLOCKED_REASONS['question']),
                'closed', 'account', 'on_computer', 'no_push_access', 'paused' => $make('blocked', why: self::BLOCKED_REASONS[$reason]),
                default => null,
            };

            if ($special !== null) {
                return $special;
            }
        }

        if ($next['step'] === 'fix') {
            return $make('fixing');
        }

        // A stop was handled above, so there is nothing to continue: a failed review can only be asked for again.
        if ($review['state'] === 'failed') {
            return $make('failed');
        }

        return self::settled($row, $review, $counts, $next['at']?->toIso8601String());
    }

    /**
     * The status when Yak has nothing running: what is waiting for a person, or how far the pull request is from merging.
     *
     * @param  ReviewRow  $review
     * @param  ReviewStatusCounts  $counts
     * @param  string|null  $reviewAt  when the next review starts
     * @return ReviewStatus
     */
    private static function settled(ThreadRepository $row, array $review, array $counts, ?string $reviewAt): array
    {
        $key = match (true) {
            $counts['questions'] > 0 || $counts['stuck'] > 0 => 'needs_you',
            $counts['replies'] > 0 => 'reply',
            $counts['toFix'] > 0 => 'blocked',
            $review['reviewedSha'] === null => 'not_reviewed',
            $review['isBehindHead'] => 'unreviewed_commits',
            $review['state'] === 'deep_held' => 'deep_waiting',
            default => null,
        };
        $at = match ($key) {
            'unreviewed_commits' => $reviewAt,
            'deep_waiting' => $review['deep']['heldUntil'] ?? null,
            default => null,
        };

        if ($key !== null) {
            return self::make($key, $counts, $at, hasOpenQuestion: $counts['questions'] > 0);
        }

        $blockers = self::blockers($row, $review);
        $isReady = $blockers === [] && $review['findings']['open'] === 0;

        return self::make($isReady ? 'ready' : 'reviewed', $counts, blockers: $blockers);
    }

    /**
     * What stands between a reviewed pull request and a merge, in the order a person fixes it: checks, conflict,
     * teammates, approval. Checks that still run come last, because nobody has to act on them.
     *
     * @param  ReviewRow  $review
     * @return list<array{kind: 'checks'|'conflict'|'teammate'|'approval'|'checks_running', name: ?string}>
     */
    private static function blockers(ThreadRepository $row, array $review): array
    {
        $blockers = [];

        if ($row->ci_status === 'failing') {
            $blockers[] = ['kind' => 'checks', 'name' => null];
        }

        if ($row->pull_request_mergeable_state === 'dirty') {
            $blockers[] = ['kind' => 'conflict', 'name' => null];
        }

        foreach ($review['teammates'] as $teammate) {
            if (in_array($teammate['state'], ['requested', 'changes_requested'], true) || $teammate['openThreads'] > 0) {
                $blockers[] = ['kind' => 'teammate', 'name' => $teammate['login']];
            }
        }

        if ($blockers === [] && $row->pull_request_mergeable_state === 'blocked' && ! in_array($row->ci_status, ['running', 'failing'], true)) {
            $blockers[] = ['kind' => 'approval', 'name' => null];
        }

        if ($row->ci_status === 'running') {
            $blockers[] = ['kind' => 'checks_running', 'name' => null];
        }

        return $blockers;
    }

    /**
     * @param  ReviewStatusCounts  $counts
     * @param  list<array{kind: 'checks'|'conflict'|'teammate'|'approval'|'checks_running', name: ?string}>  $blockers
     * @return ReviewStatus
     */
    private static function make(string $key, array $counts, ?string $at = null, ?string $reason = null, array $blockers = [], bool $hasOpenQuestion = false): array
    {
        return ['key' => $key, 'tone' => self::TONES[$key], 'counts' => $counts, 'at' => $at, 'reason' => $reason, 'blockers' => $blockers, 'hasOpenQuestion' => $hasOpenQuestion];
    }

    /**
     * One helper gives every count on every surface.
     *
     * @param  ReviewRow|null  $review
     * @param  list<array<string, mixed>>  $items  what a fix turn would take now
     * @return ReviewStatusCounts
     */
    private static function counts(ThreadRepository $row, ?array $review = null, array $items = []): array
    {
        $url = (string) $row->pull_request_url;
        $plan = ReviewAddressItem::query()->where('pr_url', $url)->whereNull('taken_off_by_user_id')->get();
        $questions = self::openQuestions($row, $url);
        $runId = $row->review_fix_run_id ?? $plan->whereNotNull('task_run_id')->max('task_run_id');
        $own = $plan->where('task_run_id', $runId)->where('status', '!=', 'asking');
        $isStopped = $row->review_stopped_for !== null && $row->review_stopped_for !== 'person';

        return [
            'done' => $own->whereIn('status', self::SETTLED)->count(),
            'total' => $own->count() ?: max(0, count($items) - $questions),
            'questions' => $questions,
            'stuck' => self::heldItems($url) + ($isStopped ? count($items) : 0),
            'replies' => $plan->where('reply_status', 'ready')->count(),
            'toFix' => count($items),
            'newCommits' => $review !== null && $review['isBehindHead'] ? 1 : 0,
            'round' => (int) $row->review_rounds,
        ];
    }

    /**
     * Items whose last word is that the fix did not work: not settled or taken off since, and not of a finding that a
     * later review found fixed.
     */
    private static function heldItems(string $url): int
    {
        $held = ReviewAddressItem::query()->whereIn('id', ReviewAddressItem::query()->where('pr_url', $url)->groupBy('item_key')->selectRaw('max(id)'))
            ->where('status', 'held')->whereNull('taken_off_by_user_id')->get();
        $findingIds = $held->where('kind', ReviewAddressItem::KIND_FINDING)->map(fn (ReviewAddressItem $item): int => $item->subjectId());
        $resolved = $findingIds->isEmpty() ? 0 : PrReviewFinding::query()->whereIn('id', $findingIds)->whereIn('resolution_status', PrReviewFinding::CLOSED_STATUSES)->count();

        return $held->count() - $resolved;
    }

    /**
     * Steps of the thread's open question cards that ask about an item of this pull request and wait for an answer.
     */
    private static function openQuestions(ThreadRepository $row, string $url): int
    {
        $keys = [];

        foreach (ReviewQuestionCard::query()->where('thread_id', $row->thread_id)->where('state', 'open')->get() as $card) {
            foreach ($card->currentSteps() as $step) {
                if (($step['itemKey'] ?? null) !== null && ($step['sentAt'] ?? null) === null) {
                    $keys[] = (string) $step['itemKey'];
                }
            }
        }

        if ($keys === []) {
            return 0;
        }

        $findingIds = array_map(fn (string $key): int => (int) substr($key, 8), array_filter($keys, fn (string $key): bool => str_starts_with($key, 'finding:')));
        $ofFindings = $findingIds === [] ? 0 : PrReviewFinding::query()->whereIn('id', $findingIds)->where('pr_url', $url)->count();
        $others = array_values(array_filter($keys, fn (string $key): bool => ! str_starts_with($key, 'finding:')));

        return $ofFindings + ($others === [] ? 0 : ReviewAddressItem::query()->where('pr_url', $url)->whereIn('item_key', $others)->count());
    }
}
