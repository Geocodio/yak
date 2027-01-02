<?php

namespace App\Http\Resources;

use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\ReviewAddressItem;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Reviews\ReviewAddressItems;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What the Review tab shows of one pull request: every review item with the one state a person reads (needs a decision,
 * being fixed, fixed, confirmed, left as is, withdrawn), the rounds with what each did, the commits Yak pushed between
 * them, and the checks for the ready-to-merge list. Built from the database alone. The array shapes are the source of
 * truth for `ReviewTab` in `resources/js/types/reviews.ts`.
 *
 * An item's `state` is `decide` (a step of the open question card asks about it), `open` (nobody has started on it),
 * `queued`, `fixing`, `fixed` (Yak pushed a fix that no review has confirmed yet), `confirmed` (a later round confirmed
 * the fix), `decided` (a person answered and no code change followed), `left` (Yak settled it without a change and said
 * why), `already_fine` (there was nothing left to change), `wont_fix` (a person said not to fix it), `held` (the fix did not pass) or `withdrawn`.
 *
 * A finding that a later review raised again is one item: the later one, with the keys of the earlier ones in `earlierKeys`
 * and what Yak did about each in `tries`, oldest first. `question` is what Yak asks about the item, with the public id of the
 * thread to answer in when that is not this one.
 *
 * @phpstan-import-type FindingRating from FindingRatingData
 * @phpstan-import-type ReviewRow from ThreadReviews
 * @phpstan-import-type ReviewItem from ReviewAddressItems
 * @phpstan-import-type ThreadFeedback from ThreadFeedbackData
 *
 * @phpstan-type ReviewTabItem array{
 *     key: string,
 *     findingId: ?int,
 *     stepId: ?string,
 *     severity: ?string,
 *     category: ?string,
 *     isQuestion: bool,
 *     source: string,
 *     authorLogin: ?string,
 *     file: ?string,
 *     line: ?int,
 *     sentence: string,
 *     foundIn: array{kind: 'round'|'deep'|'github', round: ?int},
 *     state: string,
 *     reason: ?string,
 *     sha: ?string,
 *     commitUrl: ?string,
 *     confirmedInRound: ?int,
 *     answer: ?array{choices: list<string>, note: ?string, byName: string},
 *     reply: ?array{id: int, threadId: string, body: string, status: string, error: ?string},
 *     proof: ?string,
 *     rating: ?FindingRating,
 *     request: ?array{kind: 'fix'|'revert'|'option', option: ?string, byName: string, canUndo: bool},
 *     choice: ?array{label: string, reason: string, options: list<array{label: string, description: string}>},
 *     question: ?array{text: string, threadId: ?string},
 *     tries: list<ReviewTabTry>,
 *     earlierKeys: list<string>,
 * }
 * @phpstan-type ReviewTabTry array{round: int, outcome: 'fixed'|'failed'|'not_pushed'|'left', what: ?string, sha: ?string, commitUrl: ?string, review: ?string}
 * @phpstan-type ReviewTabRound array{
 *     key: string,
 *     kind: 'round'|'deep',
 *     number: int,
 *     at: string,
 *     sha: ?string,
 *     scope: ?string,
 *     state: 'done'|'running'|'held'|'failed',
 *     verdict: ?string,
 *     summary: string,
 *     counts: array{found: int, mustFix: int, shouldFix: int, nits: int, questions: int, confirmed: int, proved: int, withdrawn: int},
 *     githubUrl: ?string,
 * }
 * @phpstan-type ReviewTabCommit array{sha: string, url: string, at: string, itemKeys: list<string>}
 * @phpstan-type ReviewTab array{
 *     url: string,
 *     number: int,
 *     repo: string,
 *     items: list<ReviewTabItem>,
 *     rounds: list<ReviewTabRound>,
 *     commits: list<ReviewTabCommit>,
 *     checks: array{state: 'passed'|'failed'|'running'|'none', passed: int, total: int},
 *     feedback?: ThreadFeedback,
 * }
 */
final class ThreadReviewTabData
{
    private const SEVERITY_ORDER = ['must_fix' => 0, 'should_fix' => 1, 'consider' => 2];

    /**
     * @param  list<ReviewRow>  $rows
     * @return list<ReviewTab>
     */
    public static function for(Thread $thread, ?User $viewer, array $rows, bool $isAddressing): array
    {
        $urls = array_map(fn (array $row): string => $row['pullRequest']['url'], $rows);
        $reviews = PrReview::query()->withoutGlobalScopes()->whereIn('pr_url', $urls)->orderBy('id')->get()->groupBy('pr_url');
        $allFindings = PrReviewFinding::query()->whereIn('pr_url', $urls)->orderBy('id')->get();
        $findings = $allFindings->groupBy('pr_url');
        $comments = PrReviewComment::query()->whereIn('id', $allFindings->pluck('pr_review_comment_id')->filter()->all())->get(['id', 'resolved_in_review_id'])->keyBy('id');
        $ratings = FindingRatingData::ratingsOf($viewer, $allFindings->modelKeys());
        $plan = ReviewAddressItem::query()->with('thread:id,public_id')->whereIn('pr_url', $urls)->lastWordLast()->get()->groupBy('pr_url');
        $steps = self::stepsByItem([$thread->id, ...array_diff(array_column($rows, 'threadId'), [$thread->id])]);
        $holders = Thread::query()->withoutGlobalScopes()->whereIn('id', array_column($rows, 'threadId'))->get();
        $threads = $holders->whereNotIn('id', [$thread->id])->pluck('public_id', 'id')->all();
        // The last one of a thread wins, as in ThreadTurns::activeTurn().
        $activeRunIds = TaskRun::query()->whereIn('thread_id', $holders->modelKeys())->whereIn('turn_state', ThreadTurns::ACTIVE_STATES)->orderBy('id')->pluck('id', 'thread_id');
        $openTeammateItems = collect(app(ReviewAddressItems::class)->openTeammateItems($rows))->groupBy(fn (array $item): string => $item['pr']['url']);
        $repositoryRows = ThreadRepository::query()->whereIn('pull_request_url', $urls)->orderBy('id')->get()->keyBy(fn (ThreadRepository $held): string => $held->pull_request_url . '|' . $held->thread_id);

        return array_map(fn (array $row): array => self::tab(
            $row,
            $reviews->get($row['pullRequest']['url'], new Collection),
            $findings->get($row['pullRequest']['url'], new Collection),
            $comments,
            $plan->get($row['pullRequest']['url'], new Collection),
            $steps,
            $openTeammateItems->get($row['pullRequest']['url'], new Collection),
            $repositoryRows->get($row['pullRequest']['url'] . '|' . $row['threadId']),
            $viewer,
            $ratings,
            $isAddressing,
            $threads,
            $activeRunIds->get($row['threadId']),
        ), $rows);
    }

    /**
     * @param  ReviewRow  $row
     * @param  Collection<int, PrReview>  $reviews  every round, oldest first; a full round dismisses the ones before it, and what they found still counts
     * @param  Collection<int, PrReviewFinding>  $findings
     * @param  Collection<int, PrReviewComment>  $comments
     * @param  Collection<int, ReviewAddressItem>  $words  every plan row, the last word on each item last
     * @param  array<string, array{step: array<string, mixed>, isOpen: bool, threadId: int}>  $steps  the question about each item
     * @param  Collection<int, ReviewItem>  $openTeammateItems
     * @param  Collection<int, PrReviewRating>  $ratings
     * @param  array<int, string>  $threads  the public ids of the other threads that hold a pull request
     * @return ReviewTab
     */
    private static function tab(array $row, Collection $reviews, Collection $findings, Collection $comments, Collection $words, array $steps, Collection $openTeammateItems, ?ThreadRepository $repositoryRow, ?User $viewer, Collection $ratings, bool $isAddressing, array $threads, ?int $activeRunId): array
    {
        $plan = $words->keyBy('item_key');
        $url = $row['pullRequest']['url'];
        $current = $reviews->whereNull('dismissed_at')->last();
        // A question stays in the list also when a later review of the whole pull request replaced its finding.
        $live = ThreadReviews::liveFindings($reviews, $findings)->merge($findings->filter(fn (PrReviewFinding $finding): bool => isset($steps["finding:{$finding->id}"])))->unique('id');
        $reviews = $reviews->where('id', '<=', $current->id ?? 0)->values();
        $roundOf = $reviews->values()->mapWithKeys(fn (PrReview $review, int $index): array => [$review->id => $index + 1]);

        $repeats = $findings->whereNotNull('repeats_finding_id')->mapWithKeys(fn (PrReviewFinding $finding): array => [$finding->id => (int) $finding->repeats_finding_id])->all();
        // What a later finding raises again is the same problem, so the list has it once while both are open or both dismissed.
        $isDismissed = fn (PrReviewFinding $finding): bool => $finding->resolution_status === PrReviewFinding::STATUS_WONT_FIX;
        $earlierOf = fn (Collection $later): array => array_merge(...$later->map(fn (PrReviewFinding $finding): array => PrReviewFinding::earlierIds($finding->id, $repeats))->values()->all());
        $raisedAgain = $earlierOf($live->filter(fn (PrReviewFinding $finding): bool => $finding->isOpen()));
        $dismissedAgain = $earlierOf($live->filter($isDismissed));
        $items = [];

        foreach ($live->reject(fn (PrReviewFinding $finding): bool => in_array($finding->id, $finding->isOpen() ? $raisedAgain : ($isDismissed($finding) ? $dismissedAgain : []), true)) as $finding) {
            $key = "finding:{$finding->id}";
            $earlierIds = PrReviewFinding::earlierIds($finding->id, $repeats);
            $earlierKeys = array_map(fn (int $id): string => "finding:{$id}", $earlierIds);
            $step = $steps[$key] ?? null;

            foreach ($finding->isOpen() ? $earlierKeys : [] as $earlierKey) {
                $step = $step === null && ($steps[$earlierKey]['isOpen'] ?? false) ? $steps[$earlierKey] : $step;
            }

            $resolvedIn = $finding->pr_review_comment_id === null ? null : $comments->get($finding->pr_review_comment_id)?->resolved_in_review_id;
            $items[] = self::item($key, $plan->get($key), $step, $isAddressing, [
                'findingId' => $finding->id,
                'severity' => $finding->severity,
                'category' => $finding->category,
                'isQuestion' => $finding->is_question,
                'source' => $finding->source === PrReviewFinding::SOURCE_DEEP ? 'deep' : 'yak',
                'authorLogin' => null,
                'file' => $finding->file_path,
                'line' => $finding->line_number,
                'sentence' => ThreadReviewsData::sentence($finding->body),
                'foundIn' => ['kind' => $finding->source === PrReviewFinding::SOURCE_DEEP ? 'deep' : 'round', 'round' => $roundOf->get($finding->pr_review_id)],
                'resolution' => $finding->resolution_status,
                'confirmedInRound' => $resolvedIn === null ? null : $roundOf->get($resolvedIn),
                'proof' => in_array($finding->proof_status, ['reproduced', 'traced'], true) ? $finding->proof_status : null,
                'rating' => FindingRatingData::for($finding, $viewer, $ratings),
                'isRejected' => $finding->resolution_status === 'still_outstanding' && ($plan->get($key)?->created_at?->lessThan($current?->submitted_at) ?? false),
            ], $url, $threads, self::tries([...array_reverse($earlierIds), $finding->id], $words, $findings, $reviews, $activeRunId, $url), $earlierKeys);
        }

        $teammateKeys = $plan->filter(fn (ReviewAddressItem $item): bool => $item->isFromTeammate())->keys()->merge($openTeammateItems->pluck('key'))->unique();

        foreach ($teammateKeys as $key) {
            $planned = $plan->get($key);
            $open = $openTeammateItems->firstWhere('key', $key);
            $items[] = self::item((string) $key, $planned, $steps[$key] ?? null, $isAddressing, [
                'findingId' => null,
                'severity' => null,
                'category' => null,
                'isQuestion' => false,
                'source' => 'teammate',
                'authorLogin' => $planned->author_login ?? ($open['author'] ?? null),
                'file' => $planned->file_path ?? ($open['file'] ?? null),
                'line' => $planned->line_number ?? ($open['line'] ?? null),
                'sentence' => (string) ($planned->summary ?? ($open['summary'] ?? '')),
                'foundIn' => ['kind' => 'github', 'round' => null],
                'resolution' => null,
                'confirmedInRound' => null,
                'proof' => null,
                'rating' => null,
                'isRejected' => false,
            ], $url, $threads);
        }

        usort($items, fn (array $a, array $b): int => [$a['source'] === 'teammate' ? 1 : 0, self::SEVERITY_ORDER[$a['severity'] ?? ''] ?? 3] <=> [$b['source'] === 'teammate' ? 1 : 0, self::SEVERITY_ORDER[$b['severity'] ?? ''] ?? 3] ?: strnatcmp($a['key'], $b['key']));

        return [
            'url' => $url,
            'number' => $row['pullRequest']['number'],
            'repo' => $row['pullRequest']['repo'],
            'items' => $items,
            'rounds' => self::rounds($reviews, $findings, $comments),
            'commits' => self::commits($plan, $url),
            'checks' => self::checks($repositoryRow),
        ];
    }

    /**
     * @param  array{findingId: ?int, severity: ?string, category: ?string, isQuestion: bool, source: string, authorLogin: ?string, file: ?string, line: ?int, sentence: string, foundIn: array{kind: 'round'|'deep'|'github', round: ?int}, resolution: ?string, confirmedInRound: ?int, proof: ?string, rating: ?FindingRating, isRejected: bool}  $facts
     * @param  array{step: array<string, mixed>, isOpen: bool, threadId: int}|null  $step
     * @param  array<int, string>  $threads
     * @param  list<ReviewTabTry>  $tries
     * @param  list<string>  $earlierKeys
     * @return ReviewTabItem
     */
    private static function item(string $key, ?ReviewAddressItem $planned, ?array $step, bool $isAddressing, array $facts, string $url, array $threads, array $tries = [], array $earlierKeys = []): array
    {
        $answer = $step === null || ! is_array($step['step']['answer'] ?? null) ? null : $step['step']['answer'];
        $state = self::state($facts['resolution'], $planned, $step !== null && $step['isOpen'], $answer !== null, $isAddressing, $facts['isRejected']);
        $sha = $planned?->sha;

        return [
            'key' => $key,
            'findingId' => $facts['findingId'],
            'stepId' => $step !== null && $step['isOpen'] ? (string) $step['step']['id'] : null,
            'severity' => $facts['severity'],
            'category' => $facts['category'],
            'isQuestion' => $facts['isQuestion'],
            'source' => $facts['source'],
            'authorLogin' => $facts['authorLogin'],
            'file' => $facts['file'],
            'line' => $facts['line'],
            'sentence' => $facts['sentence'],
            'foundIn' => $facts['foundIn'],
            'state' => $state,
            'reason' => $planned?->why,
            'sha' => $sha === null ? null : substr($sha, 0, 7),
            'commitUrl' => $sha === null ? null : "{$url}/commits/{$sha}",
            'confirmedInRound' => $state === 'confirmed' ? $facts['confirmedInRound'] : null,
            'answer' => $answer === null ? null : ['choices' => array_values($answer['choices'] ?? []), 'note' => $answer['other'] ?? null, 'byName' => (string) ($answer['byName'] ?? '')],
            'reply' => $planned?->reply_body === null ? null : ['id' => $planned->id, 'threadId' => (string) $planned->thread?->public_id, 'body' => (string) $planned->reply_body, 'status' => (string) $planned->reply_status, 'error' => $planned->reply_error],
            'proof' => $facts['proof'],
            'rating' => $facts['rating'],
            'request' => self::request($planned),
            'choice' => $planned?->choice,
            'question' => $state === 'decide' && $step !== null ? ['text' => (string) $step['step']['question'], 'threadId' => $threads[$step['threadId']] ?? null] : null,
            'tries' => $tries,
            'earlierKeys' => $earlierKeys,
        ];
    }

    /**
     * What a person pressed on the item that Yak has not finished: it can be undone until a fix turn takes it up.
     *
     * @return array{kind: 'fix'|'revert'|'option', option: ?string, byName: string, canUndo: bool}|null
     */
    private static function request(?ReviewAddressItem $planned): ?array
    {
        if ($planned === null || $planned->request === null || ! in_array($planned->status, ReviewAddressItem::OPEN_STATUSES, true)) {
            return null;
        }

        $isOption = str_starts_with($planned->request, 'option:');

        return [
            'kind' => $isOption ? 'option' : ($planned->request === 'revert' ? 'revert' : 'fix'),
            'option' => $isOption ? substr($planned->request, 7) : null,
            'byName' => (string) User::query()->whereKey($planned->requested_by_user_id)->value('name'),
            'canUndo' => $planned->task_run_id === null && $planned->status === 'queued',
        ];
    }

    /**
     * The one state a person reads. The finding's own resolution wins: a round confirmed it or withdrew it. Then the open
     * question card, then what the plan says Yak did.
     */
    private static function state(?string $resolution, ?ReviewAddressItem $planned, bool $isAsked, bool $isAnswered, bool $isAddressing, bool $isRejected): string
    {
        return match (true) {
            $resolution === 'fixed' => 'confirmed',
            $resolution === 'withdrawn' => 'withdrawn',
            $resolution === PrReviewFinding::STATUS_WONT_FIX => 'wont_fix',
            $isAsked => 'decide',
            $planned === null => 'open',
            // A review looked at the fix and left the finding open.
            $isRejected && $planned->status === 'fixed' => 'open',
            $planned->status === 'fixed' => 'fixed',
            $planned->status === 'fixing' => 'fixing',
            $planned->status === 'handled' => $isAnswered ? 'decided' : 'already_fine',
            $planned->status === 'skipped' => 'left',
            in_array($planned->status, ['wont_fix', 'held', 'withdrawn'], true) => $planned->status,
            // Queued or asking: Yak is on it while its turn runs; afterwards it waits for the next Address.
            default => $isAddressing ? ($planned->status === 'asking' ? 'fixing' : 'queued') : 'open',
        };
    }

    /**
     * What Yak did about a problem, over every finding that raised it, oldest first.
     *
     * @param  list<int>  $findingIds  oldest first
     * @param  Collection<int, ReviewAddressItem>  $words
     * @param  Collection<int, PrReviewFinding>  $findings
     * @param  Collection<int, PrReview>  $reviews
     * @return list<ReviewTabTry>
     */
    private static function tries(array $findingIds, Collection $words, Collection $findings, Collection $reviews, ?int $activeRunId, string $url): array
    {
        $tries = [];

        foreach ($findingIds as $index => $findingId) {
            $next = $findings->firstWhere('id', $findingIds[$index + 1] ?? null);
            $rows = $words->where('item_key', "finding:{$findingId}")->whereNotNull('task_run_id')->where('task_run_id', '!=', $activeRunId)->whereIn('status', ['fixed', 'held', 'skipped', 'handled', 'fixing'])->sortBy('id')->values();

            foreach ($rows as $position => $row) {
                $isLast = $position === $rows->count() - 1;
                $tries[] = [
                    'round' => max(1, $reviews->filter(fn (PrReview $review): bool => $review->submitted_at !== null && $row->created_at !== null && $review->submitted_at->lessThanOrEqualTo($row->created_at))->count()),
                    'outcome' => match ($row->status) {
                        'fixed' => 'fixed',
                        'held' => 'failed',
                        'fixing' => 'not_pushed',
                        default => 'left',
                    },
                    'what' => $row->why,
                    'sha' => $row->sha === null || $row->status !== 'fixed' ? null : substr($row->sha, 0, 7),
                    'commitUrl' => $row->sha === null || $row->status !== 'fixed' ? null : "{$url}/commits/{$row->sha}",
                    'review' => $row->status !== 'fixed' ? null : (filled($said = $row->review_answer ?? ($isLast ? $next?->body : null)) ? ThreadReviewsData::sentence($said) : null),
                ];
            }
        }

        return $tries;
    }

    /**
     * The last question about each item, over every card of the threads: open steps ask, sent ones carry the answer. An
     * open one wins, then the thread that comes first.
     *
     * @param  list<int>  $threadIds
     * @return array<string, array{step: array<string, mixed>, isOpen: bool, threadId: int}>
     */
    private static function stepsByItem(array $threadIds): array
    {
        $threadIds = array_values(array_unique($threadIds));
        $waiting = ReviewQuestionCards::waitingItemKeysOfEach($threadIds);
        $cards = ReviewQuestionCard::query()->whereIn('thread_id', $threadIds)->whereIn('state', ['open', 'sent'])->orderBy('id')->get()->groupBy('thread_id');
        $byItem = [];

        foreach (array_reverse($threadIds) as $threadId) {
            foreach (self::stepsOf($threadId, $cards->get($threadId, new Collection), $waiting[$threadId]) as $key => $step) {
                if (! ($byItem[$key]['isOpen'] ?? false) || $step['isOpen']) {
                    $byItem[$key] = $step;
                }
            }
        }

        return $byItem;
    }

    /**
     * @param  Collection<int, ReviewQuestionCard>  $cards  the open and sent ones of the thread, oldest first
     * @param  list<string>  $waiting  the items its open questions wait for an answer on
     * @return array<string, array{step: array<string, mixed>, isOpen: bool, threadId: int}>
     */
    private static function stepsOf(int $threadId, Collection $cards, array $waiting): array
    {
        $byItem = [];

        foreach ($cards as $card) {
            foreach ($card->currentSteps() as $step) {
                $key = ReviewQuestionCards::itemKeyOf($step);

                if ($key !== null) {
                    $byItem[$key] = ['step' => $step, 'isOpen' => $card->state === 'open' && ($step['sentAt'] ?? null) === null && in_array($key, $waiting, true), 'threadId' => $threadId];
                }
            }
        }

        return $byItem;
    }

    /**
     * Each round and each deep review, oldest first.
     *
     * @param  Collection<int, PrReview>  $reviews
     * @param  Collection<int, PrReviewFinding>  $findings
     * @param  Collection<int, PrReviewComment>  $comments
     * @return list<ReviewTabRound>
     */
    private static function rounds(Collection $reviews, Collection $findings, Collection $comments): array
    {
        $rounds = [];

        foreach ($reviews->values() as $index => $review) {
            $number = $index + 1;
            $own = $findings->where('pr_review_id', $review->id);
            $fast = $own->where('source', PrReviewFinding::SOURCE_FAST);
            $confirmed = $findings->filter(fn (PrReviewFinding $finding): bool => $finding->pr_review_comment_id !== null && $comments->get($finding->pr_review_comment_id)?->resolved_in_review_id === $review->id)->count();
            $count = fn (Collection $set, string $severity): int => $set->filter(fn (PrReviewFinding $finding): bool => ! $finding->is_question && $finding->severity === $severity)->count();

            $rounds[] = [
                'key' => "r{$number}",
                'kind' => 'round',
                'number' => $number,
                'at' => (string) (($review->submitted_at ?? $review->created_at)?->toIso8601String()),
                'sha' => substr($review->commit_sha_reviewed, 0, 7),
                'scope' => $review->review_scope,
                'state' => 'done',
                'verdict' => ThreadReviewsData::verdictLabel($review->verdict, $review->risk_assessment),
                'summary' => Str::limit(ThreadReviewsData::sentence((string) $review->summary), 240),
                'counts' => ['found' => $fast->count(), 'mustFix' => $count($fast, 'must_fix'), 'shouldFix' => $count($fast, 'should_fix'), 'nits' => $count($fast, 'consider'), 'questions' => $fast->where('is_question', true)->count(), 'confirmed' => $confirmed, 'proved' => 0, 'withdrawn' => 0],
                'githubUrl' => $review->github_review_id === null ? null : "{$review->pr_url}#pullrequestreview-{$review->github_review_id}",
            ];

            $deepStatus = $review->deep_review['status'] ?? null;

            if (in_array($deepStatus, ['pending', 'running', 'done', 'failed'], true)) {
                $deep = $own->where('source', PrReviewFinding::SOURCE_DEEP);
                $rounds[] = [
                    'key' => "deep{$number}",
                    'kind' => 'deep',
                    'number' => $number,
                    'at' => (string) ($review->pipeline['deep']['finished_at'] ?? $review->updated_at?->toIso8601String()),
                    'sha' => substr($review->commit_sha_reviewed, 0, 7),
                    'scope' => null,
                    'state' => match ($deepStatus) {
                        'done' => 'done',
                        'failed' => 'failed',
                        default => isset($review->deep_review['held']) ? 'held' : 'running',
                    },
                    'verdict' => null,
                    'summary' => '',
                    'counts' => [
                        'found' => $deep->count(), 'mustFix' => $count($deep, 'must_fix'), 'shouldFix' => $count($deep, 'should_fix'), 'nits' => $count($deep, 'consider'), 'questions' => $deep->where('is_question', true)->count(), 'confirmed' => 0,
                        'proved' => $own->filter(fn (PrReviewFinding $finding): bool => in_array($finding->proof_status, ['reproduced', 'traced'], true))->count(),
                        'withdrawn' => $fast->where('resolution_status', 'withdrawn')->count(),
                    ],
                    'githubUrl' => null,
                ];
            }
        }

        return $rounds;
    }

    /**
     * The commits Yak pushed for review items, oldest first, each with the items it settled.
     *
     * @param  Collection<string, ReviewAddressItem>  $plan
     * @return list<ReviewTabCommit>
     */
    private static function commits(Collection $plan, string $url): array
    {
        return array_values($plan->filter(fn (ReviewAddressItem $item): bool => $item->sha !== null)
            ->groupBy('sha')
            ->map(fn (Collection $items, string $sha): array => [
                'sha' => substr($sha, 0, 7),
                'url' => "{$url}/commits/{$sha}",
                'at' => (string) $items->min('updated_at')?->toIso8601String(),
                'itemKeys' => array_values($items->pluck('item_key')->all()),
            ])
            ->sortBy('at')
            ->values()
            ->all());
    }

    /**
     * The pull request's checks, as the thread last heard of them.
     *
     * @return array{state: 'passed'|'failed'|'running'|'none', passed: int, total: int}
     */
    private static function checks(?ThreadRepository $row): array
    {
        $checks = $row->ci_checks ?? [];

        return [
            'state' => match ($row?->ci_status) {
                'passing' => 'passed',
                'failing' => 'failed',
                'running' => 'running',
                default => 'none',
            },
            'passed' => count(array_filter($checks, fn (array $check): bool => in_array($check['state'], ['success', 'passed', 'passing', 'skipped', 'neutral'], true))),
            'total' => count($checks),
        ];
    }
}
