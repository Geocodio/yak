<?php

namespace App\Http\Resources;

use App\Models\PrReviewFinding;
use App\Models\ReviewAddressItem;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\CiFailure\KnownCiFixes;
use App\Services\Threads\Reviews\ReviewAddressItems;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadTurns;
use App\Support\ReviewWording;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Where the review of one pull request stands, decided once for every surface: the header pill, the bar above the
 * message box, the Review tab, the GitHub check and the notifications. The first match wins, in the order of the
 * review loop's design. Built from stored data alone. The array shape is the source of truth for `ReviewStatus` in
 * `resources/js/threads/reviewStatus.ts`, which only words it.
 *
 * `tone` is `idle` (nothing to do now), `work` (Yak), `you` (a person's turn) or `good`. `ready` means that GitHub lets the
 * pull request merge. `reviewed` means that Yak is done and something else stands before the merge: `blockers` says what,
 * the one to act on first. A blocker's `kind` is `checks` (one for each failed check, with its `name` and its page on
 * GitHub as `url`, and the `fix` that Yak makes for it in another thread, or a single one without a name when nobody knows which failed), `conflict`, `draft`, `teammate` (`name` still has to review),
 * `approval` (GitHub wants one and nobody is asked), `behind`, `github` (a rule of GitHub's that Yak does not know),
 * `findings` (open ones that no thread of Yak's works on) or `checks_running`.
 *
 * `people` is filled once Yak is done: who approved, since when a reviewer is asked, how many approvals GitHub wants,
 * whether anybody can still be asked, and to whom a reply of Yak's waits to be posted.
 *
 * `stop` is filled when the loop gave up on open items: `reason` is `returned` (only findings are left that two fixes did not solve),
 * `rounds`, `no_push` or `failed`, `count` says how many items it is about and `rounds` how often Yak tried since a person
 * last let it go on. `counts.round` is the number of the last review, over the whole life of the pull request, and
 * `counts.retries` says how many of the `total` items had a fix before that did not work, `counts.asked` how many are a
 * fix that a person wants reverted or made another way.
 *
 * @phpstan-import-type ReviewRow from ThreadReviews
 * @phpstan-import-type ReviewItem from ReviewAddressItems
 * @phpstan-import-type KnownCiFixShape from KnownCiFixData
 *
 * @phpstan-type ReviewStatusReads array{owner: ?ThreadRepository, words: Collection<int, ReviewAddressItem>, askedKeys: list<string>, openItems: list<ReviewItem>|null}
 * @phpstan-type ReviewStatusCounts array{done: int, total: int, questions: int, stuck: int, replies: int, toFix: int, newCommits: int, round: int, retries: int, asked: int}
 * @phpstan-type ReviewBlocker array{kind: 'checks'|'conflict'|'draft'|'teammate'|'approval'|'behind'|'github'|'findings'|'checks_running', name: ?string, url?: string, fix?: KnownCiFixShape}
 * @phpstan-type ReviewPeople array{approvedBy: list<string>, isAsked: bool, askedAt: ?string, approvalsNeeded: ?int, canAssign: bool, replyTo: list<string>, isDecline: bool}
 * @phpstan-type ReviewStop array{reason: string, count: int, rounds: int}
 * @phpstan-type ReviewStatus array{key: string, tone: 'idle'|'work'|'you'|'good', counts: ReviewStatusCounts, at: ?string, reason: ?string, blockers: list<ReviewBlocker>, people: ReviewPeople, hasOpenQuestion: bool, stop: ?ReviewStop}
 */
final class ReviewStatusData
{
    private const TONES = [
        'merged' => 'idle', 'closed' => 'idle', 'off' => 'idle', 'skipped' => 'idle', 'unreviewed_commits' => 'idle', 'not_reviewed' => 'idle',
        'reviewing' => 'work', 'resolving' => 'work', 'fixing' => 'work', 'checking' => 'work', 'deep_waiting' => 'work',
        'paused' => 'you', 'failed' => 'you', 'needs_you' => 'you', 'reply' => 'you', 'blocked' => 'you',
        'ready' => 'good', 'reviewed' => 'idle',
    ];

    /** What a person has to act on; the others pass by themselves or wait for somebody else. */
    private const BLOCKERS_FOR_YOU = ['checks', 'conflict', 'draft', 'approval', 'behind', 'github'];

    private const NO_PEOPLE = ['approvedBy' => [], 'isAsked' => false, 'askedAt' => null, 'approvalsNeeded' => null, 'canAssign' => false, 'replyTo' => [], 'isDecline' => false];

    private const BLOCKED_REASONS = [
        'closed' => 'The thread is closed',
        'account' => 'Waits for a Claude account',
        'on_computer' => 'The thread runs on a computer',
        'server_unreachable' => 'The server of its sandbox does not answer',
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
     * @param  ReviewStatusReads|null  $reads  what {@see forEach()} read for all pull requests at once
     * @return ReviewStatus
     */
    public static function for(ThreadRepository $row, ?array $review = null, ?array $reads = null): array
    {
        $owner = match (true) {
            $row->pull_request_state !== 'open' => null,
            $reads !== null => $reads['owner'],
            default => app(ReviewLoop::class)->rowOf((string) $row->pull_request_url),
        };

        if ($owner !== null && $owner->id !== $row->id) {
            $status = self::ofRow($owner);

            // A main thread and its sub-threads act on each other's pull requests, so to them it is no other thread. What
            // blocks a reviewed pull request sits on GitHub, so every thread names it.
            $roots = Thread::query()->withoutGlobalScopes()->whereIn('id', [$owner->thread_id, $row->thread_id])->get()->map(fn (Thread $thread): int => $thread->root_thread_id ?? $thread->id)->unique();

            return in_array($status['tone'], ['work', 'you'], true) && $status['key'] !== 'reviewed' && $roots->count() > 1 ? [...$status, 'reason' => self::ELSEWHERE] : $status;
        }

        return self::ofRow($row, $review, $reads);
    }

    /**
     * {@see for()} of several pull requests. The plans, the questions, the owners and the open items are read for all of
     * them at once; what the review loop asks about the thread of a reviewed one is still read for each.
     *
     * @param  array<string, array{row: ThreadRepository, review: ReviewRow}>  $pullRequests  by pull request URL
     * @return array<string, ReviewStatus> by pull request URL
     */
    public static function forEach(array $pullRequests): array
    {
        $urls = array_keys($pullRequests);
        $owners = app(ReviewLoop::class)->rowOfEach($urls);
        $words = ReviewAddressItem::query()->whereIn('pr_url', $urls)->lastWordLast()->get()->groupBy('pr_url');
        $askedKeys = ReviewQuestionCards::waitingItemKeysOfEach(array_values(array_unique(array_map(fn (array $pullRequest): int => $pullRequest['row']->thread_id, array_values($pullRequests)))));
        // Only these get as far as the open items.
        $reviewed = array_filter($pullRequests, fn (array $pullRequest): bool => ! in_array($pullRequest['row']->pull_request_state, ['merged', 'closed'], true) && ! in_array($pullRequest['review']['state'], ['off', 'skipped'], true));
        $openItems = app(ReviewAddressItems::class)->openItemsOfEach(array_column($reviewed, 'review'));
        $statuses = [];

        foreach ($pullRequests as $url => ['row' => $row, 'review' => $review]) {
            $statuses[$url] = self::for($row, $review, ['owner' => $owners[$url], 'words' => $words->get($url, new Collection), 'askedKeys' => $askedKeys[$row->thread_id], 'openItems' => $openItems[$url] ?? null]);
        }

        return $statuses;
    }

    /**
     * @param  ReviewRow|null  $review
     * @param  ReviewStatusReads|null  $reads
     * @return ReviewStatus
     */
    private static function ofRow(ThreadRepository $row, ?array $review = null, ?array $reads = null): array
    {
        $review ??= app(ThreadReviews::class)->forPullRequestRows(new Collection([$row]))[0] ?? null;
        if ($row->pull_request_state === 'merged' || $row->pull_request_state === 'closed') {
            return self::make((string) $row->pull_request_state, self::counts($row, reads: $reads));
        }

        if ($review === null || in_array($review['state'], ['off', 'skipped'], true)) {
            return self::make($review['state'] ?? 'off', self::counts($row, reads: $reads), reason: $review['skip']['reason'] ?? null);
        }

        $loop = app(ReviewLoop::class);
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $items = $loop->itemsToFix($row, $reads['openItems'] ?? null);
        $next = $loop->nextStep($row, $review, $items);
        $counts = self::counts($row, $review, $items, $reads);
        $hasOpenQuestion = $counts['questions'] > 0;
        $resetsAt = $review['failure']['resetsAt'] ?? null;
        $reason = $next['reason'];
        $make = function (string $key, ?string $at = null, ?string $why = null) use (&$counts, $hasOpenQuestion, $loop, $thread, $row, $items): array {
            return self::make($key, $key === 'fixing' && $thread !== null ? self::beforeTurn($counts, $loop, $thread, $row, $items) : $counts, $at, $why, [], $hasOpenQuestion);
        };

        if ($next['step'] === 'stop') {
            $stopped = $loop->stoppedItems($row, $items);

            // The turn that runs has taken up everything the stop was about.
            if ($stopped === [] && $items !== [] && ! in_array($reason, ['usage_limit', 'person'], true) && $review['state'] !== 'failed') {
                return $make('fixing');
            }

            $returned = $reason === 'returned' ? count($loop->returnedItems($stopped)) : 0;
            $counts = in_array($reason, ['usage_limit', 'person'], true) ? $counts : self::counts($row, $review, $stopped, $reads);

            return match (true) {
                $reason === 'usage_limit' => $make('paused', $resetsAt),
                $reason === 'person' => $make('blocked', why: self::BLOCKED_REASONS['person']),
                $review['state'] === 'failed' => $make('failed'),
                default => [...$make('needs_you'), 'stop' => ['reason' => (string) $reason, 'count' => $returned ?: count($stopped), 'rounds' => (int) $row->review_rounds]],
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
                'closed', 'account', 'on_computer', 'server_unreachable', 'no_push_access', 'paused' => $make('blocked', why: self::BLOCKED_REASONS[$reason]),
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
            // Open findings that wait for a person can be fixed by the commits this review waits to read.
            $reviewAt !== null => 'unreviewed_commits',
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
            return self::make($key, $counts, $at, hasOpenQuestion: $counts['questions'] > 0, people: $key === 'reply' ? self::replyPeople((string) $row->pull_request_url) : self::NO_PEOPLE);
        }

        $names = self::names([...array_column($review['teammates'], 'login'), ...($row->pull_request_requested_reviewers ?? [])]);
        $blockers = self::blockers($row, $review, $names);
        $needsApproval = in_array('approval', array_column($blockers, 'kind'), true);
        $asked = $row->pull_request_requested_reviewers ?? [];

        return self::make($blockers === [] ? 'ready' : 'reviewed', $counts, blockers: $blockers, people: [
            ...self::NO_PEOPLE,
            'approvedBy' => array_values(array_map(fn (array $teammate): string => $names[$teammate['login']], array_filter($review['teammates'], fn (array $teammate): bool => $teammate['state'] === 'approved'))),
            'isAsked' => $asked !== [],
            'askedAt' => $asked === [] ? null : $row->pull_request_review_requested_at?->toIso8601String(),
            'approvalsNeeded' => $row->pull_request_required_approvals,
            'canAssign' => ($needsApproval || ($blockers === [] && $review['teammates'] === [])) && self::canAssign($row),
        ]);
    }

    /**
     * What stands between a reviewed pull request and a merge, in the order a person fixes it: checks, conflict,
     * teammates, approval. Checks that still run come last, because nobody has to act on them.
     *
     * @param  ReviewRow  $review
     * @param  array<string, string>  $names  login => the name to show
     * @return list<ReviewBlocker>
     */
    private static function blockers(ThreadRepository $row, array $review, array $names): array
    {
        $blockers = [];

        if ($row->ci_status === 'failing') {
            $blockers = self::failedChecks($row) ?: [['kind' => 'checks', 'name' => null]];
        }

        if ($row->pull_request_mergeable_state === 'dirty') {
            $blockers[] = ['kind' => 'conflict', 'name' => null];
        }

        if ($row->pull_request_is_draft) {
            $blockers[] = ['kind' => 'draft', 'name' => null];
        }

        foreach ($review['teammates'] as $teammate) {
            $isAsked = in_array($teammate['login'], $row->pull_request_requested_reviewers ?? [], true);

            if ($isAsked || in_array($teammate['state'], ['requested', 'changes_requested'], true) || ($teammate['state'] !== 'approved' && $teammate['openThreads'] > 0)) {
                $blockers[] = ['kind' => 'teammate', 'name' => $names[$teammate['login']]];
            }
        }

        $isBlocked = $row->pull_request_mergeable_state === 'blocked';
        $isWaitingForChecks = $row->ci_status === 'running' || ($isBlocked && $row->ci_status === null && $row->base_has_required_checks === true);
        $hasTeammate = in_array('teammate', array_column($blockers, 'kind'), true);

        // GitHub's own word decides. Until it was read once, a block that nothing else explains is most likely an approval.
        if (! $hasTeammate && ($row->pull_request_review_decision === 'review_required' || ($row->pull_request_review_decision === null && $isBlocked && $blockers === [] && ! $isWaitingForChecks))) {
            $blockers[] = ['kind' => 'approval', 'name' => null];
        }

        if ($blockers === [] && ! $isWaitingForChecks && $isBlocked) {
            $blockers[] = ['kind' => 'github', 'name' => null];
        }

        if ($row->pull_request_mergeable_state === 'behind') {
            $blockers[] = ['kind' => 'behind', 'name' => null];
        }

        if (self::hasUnsettledFindings($row, $review)) {
            $blockers[] = ['kind' => 'findings', 'name' => null];
        }

        if ($isWaitingForChecks) {
            $blockers[] = ['kind' => 'checks_running', 'name' => null];
        }

        return $blockers;
    }

    /**
     * @return list<ReviewBlocker>
     */
    private static function failedChecks(ThreadRepository $row): array
    {
        $blockers = [];
        $fixes = KnownCiFixData::all(app(KnownCiFixes::class)->forRow($row));

        foreach ($row->ci_checks ?? [] as $check) {
            // Yak's own review has a status of its own.
            if ($check['state'] === 'failing' && ! ReviewWording::isCheckName($check['name'])) {
                $blocker = ['kind' => 'checks', 'name' => $check['name'], 'url' => $check['url'] ?? "{$row->pull_request_url}/checks"];
                $fix = $fixes[$check['name']] ?? null;
                $blockers[] = $fix === null ? $blocker : [...$blocker, 'fix' => $fix];
            }
        }

        return $blockers;
    }

    /**
     * Whether an open finding has no word of Yak's or of a person's. A later review can leave a finding open that Yak
     * settled since, and that one holds nothing back. A fix is settled only once a review has closed its finding.
     *
     * @param  ReviewRow  $review
     */
    public static function hasUnsettledFindings(ThreadRepository $row, array $review): bool
    {
        if ($review['findings']['open'] === 0) {
            return false;
        }

        // An empty Eloquent collection stays one after map(), and its diff() takes models only.
        $open = app(ThreadReviews::class)->openFindings((string) $row->pull_request_url)->toBase()->reject(fn (PrReviewFinding $finding): bool => $finding->isNit())->map(fn (PrReviewFinding $finding): string => "finding:{$finding->id}");
        $settled = ReviewAddressItem::lastWords((string) $row->pull_request_url)->values()
            ->filter(fn (ReviewAddressItem $item): bool => $item->taken_off_by_user_id !== null || in_array($item->status, array_diff(self::SETTLED, ['fixed']), true))
            ->pluck('item_key');
        $repeats = $settled->isEmpty() ? [] : PrReviewFinding::repeatsOf((string) $row->pull_request_url);
        // What settles a finding also settles the earlier ones that raised the same problem.
        $earlier = $settled->filter(fn (string $key): bool => str_starts_with($key, 'finding:'))->flatMap(fn (string $key): array => array_map(fn (int $id): string => "finding:{$id}", PrReviewFinding::earlierIds((int) Str::after($key, 'finding:'), $repeats)));

        return $open->diff($settled)->diff($earlier)->isNotEmpty();
    }

    /**
     * Whether somebody of this install besides the author and the thread's owner can be asked for a review.
     */
    private static function canAssign(ThreadRepository $row): bool
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $ownerId = $thread?->effectiveOwnerUserId() ?? $thread?->rootThread()->created_by_user_id;

        return $thread !== null && app(ThreadAccess::class)->peopleWhoCanSee($thread)
            ->whereNotNull('github_login')
            ->when($row->pull_request_author_login !== null, fn ($query) => $query->whereRaw('lower(github_login) != ?', [strtolower((string) $row->pull_request_author_login)]))
            ->when($ownerId !== null, fn ($query) => $query->whereKeyNot($ownerId))
            ->exists();
    }

    /**
     * The first name of everyone who uses Yak, and the GitHub login of anybody else.
     *
     * @param  list<string>  $logins
     * @return array<string, string> login => name
     */
    public static function names(array $logins): array
    {
        $logins = array_values(array_unique($logins));
        $people = $logins === [] ? new Collection : User::query()->whereIn(DB::raw('lower(github_login)'), array_map(strtolower(...), $logins))->get(['id', 'name', 'github_login'])->keyBy(fn (User $person): string => strtolower((string) $person->github_login));
        $names = [];

        foreach ($logins as $login) {
            $names[$login] = Str::before(trim((string) $people->get(strtolower($login))?->name), ' ') ?: $login;
        }

        return $names;
    }

    /**
     * Replies that a person can post: those to a teammate. A reply on Yak's own finding posts by itself.
     *
     * @param  Collection<string, ReviewAddressItem>  $latest  the last word on every item
     * @return Collection<int, ReviewAddressItem>
     */
    private static function waitingReplies(Collection $latest): Collection
    {
        return $latest->filter(fn (ReviewAddressItem $item): bool => $item->isFromTeammate() && $item->taken_off_by_user_id === null && in_array($item->reply_status, ['ready', 'failed'], true))->values();
    }

    /**
     * @return ReviewPeople
     */
    private static function replyPeople(string $url): array
    {
        $replies = self::waitingReplies(ReviewAddressItem::lastWords($url));
        $names = self::names(array_values($replies->pluck('author_login')->filter()->map(fn (mixed $login): string => (string) $login)->all()));

        return [...self::NO_PEOPLE, 'replyTo' => array_values(array_unique($names)), 'isDecline' => $replies->every(fn (ReviewAddressItem $item): bool => $item->status === 'wont_fix' && $item->reply_status === 'ready')];
    }

    /**
     * @param  ReviewStatusCounts  $counts
     * @param  list<ReviewBlocker>  $blockers
     * @param  ReviewPeople  $people
     * @return ReviewStatus
     */
    private static function make(string $key, array $counts, ?string $at = null, ?string $reason = null, array $blockers = [], bool $hasOpenQuestion = false, array $people = self::NO_PEOPLE): array
    {
        $tone = match (true) {
            $key !== 'reviewed' || ! in_array($blockers[0]['kind'] ?? null, self::BLOCKERS_FOR_YOU, true) => self::TONES[$key],
            // Yak updates the branch with the merged fix by itself.
            ($blockers[0]['fix']['state'] ?? null) === 'merged' => 'work',
            default => 'you',
        };

        return ['key' => $key, 'tone' => $tone, 'counts' => $counts, 'at' => $at, 'reason' => $reason, 'blockers' => $blockers, 'people' => $people, 'hasOpenQuestion' => $hasOpenQuestion, 'stop' => null];
    }

    /**
     * One helper gives every count on every surface.
     *
     * @param  ReviewRow|null  $review
     * @param  list<array<string, mixed>>  $items  what a fix turn would take now
     * @param  ReviewStatusReads|null  $reads
     * @return ReviewStatusCounts
     */
    private static function counts(ThreadRepository $row, ?array $review = null, array $items = [], ?array $reads = null): array
    {
        $url = (string) $row->pull_request_url;
        $words = $reads['words'] ?? ReviewAddressItem::query()->where('pr_url', $url)->lastWordLast()->get();
        $latest = $words->keyBy('item_key');
        $plan = $words->whereNull('taken_off_by_user_id');
        $questions = self::openQuestions($url, $reads['askedKeys'] ?? ReviewQuestionCards::waitingItemKeys($row->thread_id));
        $runId = $row->review_fix_run_id ?? $plan->whereNotNull('task_run_id')->max('task_run_id');
        $own = $plan->where('task_run_id', $runId)->where('status', '!=', 'asking');
        $isStopped = $row->review_stopped_for !== null && $row->review_stopped_for !== 'person';

        return [
            'done' => $own->whereIn('status', self::SETTLED)->count(),
            'total' => $own->count() ?: count($items),
            'questions' => $questions,
            'stuck' => self::heldItems($latest) + ($isStopped ? count($items) : 0),
            'replies' => self::waitingReplies($latest)->count(),
            'toFix' => count($items),
            'newCommits' => $review !== null && $review['isBehindHead'] ? 1 : 0,
            'round' => $review['round'] ?? 0,
            'retries' => self::retries($url, array_values($own->reject(fn (ReviewAddressItem $item): bool => $item->isChangeOfFix())->pluck('item_key')->all()), $own->first()?->task_run_id),
            'asked' => $own->filter(fn (ReviewAddressItem $item): bool => $item->isChangeOfFix())->count(),
        ];
    }

    /**
     * Until the turn that fixes the items has started, the plan is still that of the last turn: the counts then come from
     * what the next one takes.
     *
     * @param  ReviewStatusCounts  $counts
     * @param  list<ReviewItem>  $items
     * @return ReviewStatusCounts
     */
    private static function beforeTurn(array $counts, ReviewLoop $loop, Thread $thread, ThreadRepository $row, array $items): array
    {
        $turn = ThreadTurns::activeTurn($thread);
        $url = (string) $row->pull_request_url;

        if ($turn !== null && ReviewAddressItem::query()->where('task_run_id', $turn->id)->where('pr_url', $url)->exists()) {
            return $counts;
        }

        // With nothing for a fix turn, the open items wait for a person or for the review of the commits a person's turn makes.
        $keys = $loop->nextFixKeys($thread, $row, $items) ?: array_column($items, 'key');

        $asked = $loop->pressedItems($thread, $url)->filter(fn (ReviewAddressItem $item): bool => $item->isChangeOfFix())->pluck('item_key')->all();

        return $keys === [] ? $counts : [...$counts, 'done' => 0, 'total' => count($keys), 'retries' => self::retries($url, array_values(array_diff($keys, $asked))), 'asked' => count($asked)];
    }

    /**
     * How many of the items an earlier turn fixed already, without success.
     *
     * @param  list<string>  $keys
     * @param  int|null  $beforeRunId  the turn that works on them; null when it has not started
     */
    private static function retries(string $url, array $keys, ?int $beforeRunId = null): int
    {
        return count(array_filter(
            ReviewAddressItem::fixesOf($url, $keys),
            fn ($fixes): bool => $fixes->contains(fn (ReviewAddressItem $fix): bool => $beforeRunId === null || $fix->task_run_id < $beforeRunId),
        ));
    }

    /**
     * Items whose last word is that the fix did not work: not settled or taken off since, and not of a finding that a
     * later review found fixed.
     *
     * @param  Collection<string, ReviewAddressItem>  $latest  the last word on every item
     */
    private static function heldItems(Collection $latest): int
    {
        $held = $latest->where('status', 'held')->whereNull('taken_off_by_user_id')
            ->reject(fn (ReviewAddressItem $item): bool => $item->kind === ReviewAddressItem::KIND_FINDING && $item->severity === 'consider' && ! $item->is_question);
        $findingIds = $held->where('kind', ReviewAddressItem::KIND_FINDING)->map(fn (ReviewAddressItem $item): int => $item->subjectId());
        $resolved = $findingIds->isEmpty() ? 0 : PrReviewFinding::query()->whereIn('id', $findingIds)->whereIn('resolution_status', PrReviewFinding::CLOSED_STATUSES)->count();

        return $held->count() - $resolved;
    }

    /**
     * Items of this pull request that a question of the thread waits for an answer on.
     *
     * @param  list<string>  $keys  {@see ReviewQuestionCards::waitingItemKeys()} of the thread
     */
    private static function openQuestions(string $url, array $keys): int
    {
        $findings = array_filter($keys, fn (string $key): bool => str_starts_with($key, 'finding:'));
        $others = array_diff($keys, $findings);

        return ($findings === [] ? 0 : PrReviewFinding::query()->whereIn('id', array_map(fn (string $key): int => (int) Str::after($key, 'finding:'), $findings))->where('pr_url', $url)->count())
            + ($others === [] ? 0 : ReviewAddressItem::query()->where('pr_url', $url)->whereIn('item_key', $others)->distinct()->count('item_key'));
    }
}
