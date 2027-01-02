<?php

namespace App\Http\Resources;

use App\Http\Controllers\Settings\GitHubAccountController;
use App\Jobs\SyncPullRequestReviewThreadsJob;
use App\Jobs\Threads\PostReviewReplyJob;
use App\Jobs\Threads\RerequestTeammatesJob;
use App\Models\ActionRun;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Reviews\FeedbackState;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\Reviews\TeammateFeedback;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadTurns;
use App\Support\Markdown;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What people said on one pull request, for the Feedback tab and the conversation: each person with their reviews, every
 * comment with the one state a person reads, and the one sentence that says where it stands. Built from the database
 * alone. The array shapes are the source of truth for `ThreadFeedback` in `resources/js/types/feedback.ts`, which only
 * words them.
 *
 * `state` of an item is one of {@see FeedbackState}. `headline.kind` is, the first that is true: `closed`, `not_posted`,
 * `choose`, `answer`, `unclear`, `decide`, `outside`, `status` with something for a person (the pull request itself waits,
 * `ReviewStatus` says for what), `working` (Yak works on what a person asked), `status` with work of Yak's own, `asked`
 * and `asked_again` (a person has to look), `ask_again` (everything a person asked is done), `approved`, `nobody` (no
 * person looked at it and somebody can be asked) and `status`.
 *
 * `load` is `loading` until GitHub was read once, `failed` when it did not answer the last time, `syncedAt` then says from
 * when the rest is, and `ready` otherwise.
 *
 * @phpstan-import-type FeedbackSubject from TeammateFeedback
 * @phpstan-import-type FeedbackComment from TeammateFeedback
 * @phpstan-import-type ReviewRow from ThreadReviews
 * @phpstan-import-type ReviewStatus from ReviewStatusData
 * @phpstan-import-type ActionRunShape from ThreadReviewsData
 *
 * @phpstan-type FeedbackAuthor array{login: string, name: string, avatarUrl: ?string, isViewer: bool}
 * @phpstan-type FeedbackCodeLine array{number: ?int, text: string, change: 'added'|'removed'|null}
 * @phpstan-type FeedbackTalkLine array{key: string, author: FeedbackAuthor, isYak: bool, isOutside: bool, html: string, at: ?string, url: ?string}
 * @phpstan-type FeedbackReply array{body: string, isFromYak: bool, error: ?string}
 * @phpstan-type FeedbackItem array{
 *     key: string,
 *     kind: 'line'|'review'|'pull_request',
 *     state: string,
 *     isOpen: bool,
 *     author: FeedbackAuthor,
 *     isOutside: bool,
 *     file: ?string,
 *     line: ?int,
 *     url: ?string,
 *     at: ?string,
 *     sentence: string,
 *     html: string,
 *     textHash: string,
 *     code: list<FeedbackCodeLine>,
 *     talk: list<FeedbackTalkLine>,
 *     reply: ?FeedbackReply,
 *     clash: ?string,
 *     reason: ?string,
 *     isFixed: bool,
 *     sha: ?string,
 *     commitUrl: ?string,
 *     canUndo: bool,
 * }
 * @phpstan-type FeedbackReview array{key: string, verdict: 'approved'|'changes_requested'|'commented'|'dismissed'|'comment', at: ?string, url: ?string, itemKeys: list<string>}
 * @phpstan-type FeedbackPerson array{author: FeedbackAuthor, isOutside: bool, verdict: 'approved'|'changes_requested'|'commented'|null, isAsked: bool, askedAt: ?string, open: int, reviews: list<FeedbackReview>, askAgain: ?ActionRunShape, canAskAgain: bool}
 * @phpstan-type FeedbackHeadline array{kind: string, people: list<FeedbackAuthor>, itemKey: ?string, count: int, fixed: int, answered: int, at: ?string}
 * @phpstan-type FeedbackEvent array{key: string, kind: 'reviewed'|'fixed'|'asked_again', at: string, author: FeedbackAuthor, isOutside: bool, verdict: ?string, url: ?string, html: string, itemKeys: list<string>, more: int, count: int, total: int, sha: ?string, commitUrl: ?string}
 * @phpstan-type ThreadFeedback array{
 *     load: 'loading'|'failed'|'retrying'|'ready',
 *     syncedAt: ?string,
 *     isClosed: bool,
 *     canSendAsPerson: bool,
 *     connectGitHubUrl: string,
 *     reviewPageUrl: string,
 *     headline: FeedbackHeadline,
 *     people: list<FeedbackPerson>,
 *     items: list<FeedbackItem>,
 *     events: list<FeedbackEvent>,
 * }
 */
final class ThreadFeedbackData
{
    /** How much of the code around a line shows. */
    private const CODE_LINES = 6;

    /** How many comments an entry in the conversation names before it counts the rest. */
    private const EVENT_COMMENTS = 3;

    /**
     * What people said on each pull request of a page, read for all of them at once.
     *
     * @param  array<string, array{row: ThreadRepository, review: ReviewRow}>  $pullRequests  by pull request URL
     * @param  array<string, ReviewStatus>  $statuses  by pull request URL
     * @return array<string, ThreadFeedback> by pull request URL
     */
    public static function forEach(Thread $page, array $pullRequests, array $statuses, ?User $viewer): array
    {
        if ($pullRequests === []) {
            return [];
        }

        $urls = array_keys($pullRequests);
        $held = new Collection(array_column($pullRequests, 'row'));
        $threadIds = array_values($held->map(fn (ThreadRepository $row): int => $row->thread_id)->unique()->all());
        $subjects = app(TeammateFeedback::class)->subjectsOfEach(array_map(fn (array $pullRequest): string => $pullRequest['row']->repo, $pullRequests));
        $allSubjects = array_merge(...array_values($subjects));
        $reviews = PrTeammateReview::query()->whereIn('pr_url', $urls)->orderBy('id')->get();
        $answers = ReviewAddressItem::query()->whereIn('pr_url', $urls)->where('source', 'teammate')->where('reply_status', 'posted')->orderBy('id')->get();
        $deciders = User::query()->whereIn('id', $answers->pluck('reply_decided_by_user_id')->filter()->unique())->get()->keyBy('id');
        $asked = $held->flatMap(fn (ThreadRepository $row): array => self::askedLogins($row));
        $authors = self::authors([...array_column($allSubjects, 'author'), ...array_merge(...array_map(fn (array $subject): array => array_column($subject['comments'], 'author'), $allSubjects)), ...$reviews->map(fn (PrTeammateReview $review): string => $review->author_login)->values()->all(), ...$asked->values()->all(), ...$deciders->map(fn (User $decider): string => (string) $decider->github_login)->filter()->values()->all()], $viewer);
        $askedKeys = $allSubjects === [] ? [] : ReviewQuestionCards::waitingItemKeysOfEach($threadIds);
        // The last one of a thread wins, as in ThreadTurns::activeTurn().
        $activeRunIds = $allSubjects === [] ? new Collection : TaskRun::query()->whereIn('thread_id', $threadIds)->whereIn('turn_state', ThreadTurns::ACTIVE_STATES)->orderBy('id')->pluck('id', 'thread_id');
        $askAgainRuns = ActionRunData::forKinds($held->map(fn (ThreadRepository $row): ?Thread => $row->thread)->filter()->values(), array_values($held->map(fn (ThreadRepository $row): string => "ask-again:{$row->id}:*")->all()), 10);
        $reviews = $reviews->groupBy('pr_url');
        $answers = $answers->groupBy('pr_url');
        $feedback = [];

        foreach ($pullRequests as $url => ['row' => $row, 'review' => $review]) {
            $feedback[$url] = self::of($page, $row, $review, $statuses[$url], $viewer, $subjects[$url], $reviews->get($url, new Collection), $answers->get($url, new Collection), $deciders, $authors, $askedKeys[$row->thread_id] ?? [], $activeRunIds->get($row->thread_id), $askAgainRuns);
        }

        return $feedback;
    }

    /**
     * @param  ReviewRow  $row
     * @param  ReviewStatus  $status
     * @param  list<FeedbackSubject>  $subjects
     * @param  Collection<int, PrTeammateReview>  $reviews
     * @param  Collection<int, ReviewAddressItem>  $answers  the replies that were posted, oldest first
     * @param  Collection<int, User>  $deciders
     * @param  array<string, FeedbackAuthor>  $authors
     * @param  list<string>  $askedKeys
     * @param  array<string, ActionRunShape>  $askAgainRuns  by kind
     * @return ThreadFeedback
     */
    private static function of(Thread $page, ThreadRepository $held, array $row, array $status, ?User $viewer, array $subjects, Collection $reviews, Collection $answers, Collection $deciders, array $authors, array $askedKeys, ?int $activeRunId, array $askAgainRuns): array
    {
        $url = (string) $held->pull_request_url;
        $isClosed = $held->pull_request_state !== 'open';
        $asked = self::askedLogins($held);
        $answers = $answers->groupBy('item_key');
        $isYakOn = $subjects !== [] && ! $isClosed && self::isYakOn($held, $row);
        $items = [];

        foreach ($subjects as $subject) {
            $state = FeedbackState::of($subject, $isYakOn, $activeRunId, $askedKeys);
            // Nobody acts on a pull request that is over.
            $state = $isClosed && ! in_array($state, FeedbackState::DONE, true) ? 'open' : $state;
            $items[] = self::item($subject, $state, $authors, $answers->get($subject['key'], new Collection), $deciders, $url);
        }

        $people = self::people($held, $row, $subjects, $items, $reviews, $authors, $asked, $isClosed, $askAgainRuns);

        return [
            'load' => match (true) {
                $held->feedback_sync_failed_at !== null => self::isReadAgain($held) ? 'retrying' : 'failed',
                $held->feedback_synced_at === null => 'loading',
                default => 'ready',
            },
            'syncedAt' => $held->feedback_synced_at?->toIso8601String(),
            'isClosed' => $isClosed,
            'canSendAsPerson' => $viewer?->github_access_token !== null,
            'connectGitHubUrl' => GitHubAccountController::connectUrl(route('threads.show', $page, false)),
            'reviewPageUrl' => route('reviews.show', [$held->repo, $held->pull_request_number], false),
            'headline' => self::headline($people, $items, $status, $isClosed, $row, $held->feedback_synced_at !== null, array_column(array_filter($subjects, FeedbackState::isReply(...)), 'key')),
            'people' => $people,
            'items' => $items,
            'events' => self::events($subjects, $items, $reviews, $people, $url),
        ];
    }

    /** @return list<string> */
    private static function askedLogins(ThreadRepository $held): array
    {
        return array_map(strtolower(...), $held->pull_request_requested_reviewers ?? []);
    }

    /** Whether a person asked for another try that is still under way. */
    private static function isReadAgain(ThreadRepository $held): bool
    {
        $run = ActionRun::query()->where('subject_type', (new Thread)->getMorphClass())->where('subject_id', $held->thread_id)->where('kind', SyncPullRequestReviewThreadsJob::kind($held->id))->latest('id')->first();

        return $run?->status === 'pending' && ! $run->isStale();
    }

    /**
     * Whether Yak goes on with the pull request by itself, so what is open is next and not just open.
     *
     * @param  ReviewRow  $row
     */
    private static function isYakOn(ThreadRepository $held, array $row): bool
    {
        $owner = app(ReviewLoop::class)->rowOf((string) $held->pull_request_url) ?? $held;
        $next = app(ReviewLoop::class)->nextStep($owner, $owner->is($held) ? $row : null);

        return ! ReviewLoop::isHeldBacklog($owner) && (in_array($next['step'], ['fix', 'review'], true)
            || ($next['step'] === 'wait' && in_array($next['reason'], ['turn_running', 'review_running', 'finishing', 'conflicts', 'request_waits', 'busy', 'quiet'], true)));
    }

    /**
     * @param  FeedbackSubject  $subject
     * @param  array<string, FeedbackAuthor>  $authors
     * @param  Collection<int, ReviewAddressItem>  $answers  the replies that were posted, oldest first
     * @param  Collection<int, User>  $deciders
     * @return FeedbackItem
     */
    private static function item(array $subject, string $state, array $authors, Collection $answers, Collection $deciders, string $url): array
    {
        $last = $subject['last'];
        $isWaitingReply = in_array($state, ['answer', 'not_posted', 'posting'], true);
        // The fix stands under a reply that waits.
        $isFixed = $state === 'fixed' || ($isWaitingReply && $subject['isSettled'] && $last?->status === 'fixed');
        $sha = $isFixed ? $last?->sha : null;

        return [
            'key' => $subject['key'],
            'kind' => match ($subject['kind']) {
                ReviewAddressItem::KIND_TEAMMATE_THREAD => 'line',
                ReviewAddressItem::KIND_TEAMMATE_REVIEW => 'review',
                default => 'pull_request',
            },
            'state' => $state,
            'isOpen' => ! in_array($state, FeedbackState::DONE, true),
            'author' => $authors[strtolower($subject['author'])],
            'isOutside' => ! $subject['isPermitted'],
            'file' => $subject['file'],
            'line' => $subject['line'],
            'url' => $subject['url'],
            'at' => $subject['at']?->toIso8601String(),
            'sentence' => self::sentence($subject['body']),
            'html' => self::html($subject['body']),
            'textHash' => TeammateFeedback::textHash($subject['body']),
            'code' => $subject['row'] instanceof PrTeammateReviewThread ? self::code($subject['row']) : [],
            'talk' => self::talk($subject, $authors, $answers, $deciders),
            'reply' => ! $isWaitingReply || $last === null ? null : [
                'body' => (string) $last->reply_body,
                'isFromYak' => $last->reply_decided_by_user_id === null,
                'error' => $state === 'not_posted' ? ($last->reply_error ?? PostReviewReplyJob::NO_ANSWER) : null,
            ],
            'clash' => $subject['clash'],
            'reason' => in_array($state, ['fixed', 'left', 'held', 'answered'], true) ? $last?->why : null,
            'isFixed' => $isFixed,
            'sha' => $sha === null ? null : substr($sha, 0, 7),
            'commitUrl' => $sha === null ? null : "{$url}/commits/{$sha}",
            'canUndo' => $subject['isPressed'] && $last !== null && $last->task_run_id === null,
        ];
    }

    /**
     * What was said under the first comment: on GitHub, and the replies that went out from here and are not read back yet.
     *
     * @param  FeedbackSubject  $subject
     * @param  array<string, FeedbackAuthor>  $authors
     * @param  Collection<int, ReviewAddressItem>  $answers
     * @param  Collection<int, User>  $deciders
     * @return list<FeedbackTalkLine>
     */
    private static function talk(array $subject, array $authors, Collection $answers, Collection $deciders): array
    {
        $lines = array_map(fn (array $comment): array => [
            'key' => "comment-{$comment['id']}",
            'author' => $authors[strtolower($comment['author'])],
            'isYak' => self::isYak($comment['author']),
            'isOutside' => ! $comment['isPermitted'] && ! self::isYak($comment['author']),
            'html' => self::html($comment['body']),
            'at' => $comment['createdAt'],
            'url' => $comment['url'],
        ], array_slice($subject['comments'], 1));
        $ids = array_column($subject['comments'], 'id');

        foreach ($answers as $answer) {
            if ($answer->reply_github_id !== null && in_array((int) $answer->reply_github_id, $ids, true)) {
                continue;
            }

            $decider = $deciders->get($answer->reply_decided_by_user_id);
            $lines[] = [
                'key' => "reply-{$answer->id}",
                'author' => $authors[strtolower((string) $decider?->github_login)] ?? ['login' => '', 'name' => $decider === null ? 'Yak' : Str::before($decider->name, ' '), 'avatarUrl' => $decider?->profilePhotoUrl(), 'isViewer' => false],
                'isYak' => $decider === null,
                'isOutside' => false,
                'html' => self::html((string) $answer->reply_body),
                'at' => $answer->updated_at?->toIso8601String(),
                'url' => null,
            ];
        }

        usort($lines, fn (array $a, array $b): int => strtotime((string) $a['at']) <=> strtotime((string) $b['at']));

        return $lines;
    }

    /**
     * One part per person who said something or was asked, whoever a person has to act on first, then the newest.
     *
     * @param  ReviewRow  $row
     * @param  list<FeedbackSubject>  $subjects
     * @param  list<FeedbackItem>  $items
     * @param  Collection<int, PrTeammateReview>  $reviews
     * @param  array<string, FeedbackAuthor>  $authors
     * @param  list<string>  $asked
     * @param  array<string, ActionRunShape>  $runs  the requests to look again, by kind
     * @return list<FeedbackPerson>
     */
    private static function people(ThreadRepository $held, array $row, array $subjects, array $items, Collection $reviews, array $authors, array $asked, bool $isClosed, array $runs): array
    {
        $verdicts = array_column($row['teammates'], 'state', 'login');
        $keysByReview = [];
        $groups = [];

        foreach ($subjects as $index => $subject) {
            $login = strtolower($subject['author']);

            if ($subject['reviewId'] !== null && $reviews->contains('github_review_id', $subject['reviewId'])) {
                $keysByReview[$subject['reviewId']][] = $subject['key'];

                continue;
            }

            $groups[$login][] = ['key' => "said:{$items[$index]['key']}", 'verdict' => 'comment', 'at' => $items[$index]['at'], 'url' => $subject['url'], 'itemKeys' => [$subject['key']]];
        }

        foreach ($reviews as $review) {
            $keys = $keysByReview[$review->github_review_id] ?? [];

            // GitHub makes a review of every answer in a talk; the talk shows it already.
            if ($keys === [] && $review->state === 'commented') {
                continue;
            }

            // The text of the review comes before its comments on lines.
            usort($keys, fn (string $a, string $b): int => (str_starts_with($a, 'review:') ? 0 : 1) <=> (str_starts_with($b, 'review:') ? 0 : 1));
            $groups[strtolower($review->author_login)][] = ['key' => "review:{$review->id}", 'verdict' => self::verdict($review->state), 'at' => $review->submitted_at?->toIso8601String(), 'url' => $review->url, 'itemKeys' => $keys];
        }

        foreach ($asked as $login) {
            $groups[$login] ??= [];
        }

        $byKey = collect($items)->keyBy('key');
        $people = [];

        foreach ($groups as $login => $said) {
            $login = (string) $login;
            usort($said, fn (array $a, array $b): int => strtotime((string) $b['at']) <=> strtotime((string) $a['at']));
            $own = $byKey->only(array_merge(...array_column($said, 'itemKeys')));
            $verdict = $verdicts[$login] ?? null;
            $verdict = in_array($verdict, ['approved', 'changes_requested'], true) ? $verdict : ($said === [] ? null : 'commented');
            $isAsked = in_array($login, $asked, true);
            $isOutside = $own->isNotEmpty() && $own->every(fn (array $item): bool => $item['isOutside']);
            $open = $own->where('isOpen', true)->count();
            $people[] = [
                'author' => $authors[$login],
                'isOutside' => $isOutside,
                'verdict' => $verdict,
                'isAsked' => $isAsked,
                'askedAt' => $isAsked ? $held->pull_request_review_requested_at?->toIso8601String() : null,
                'open' => $open,
                'reviews' => $said,
                'askAgain' => $runs[RerequestTeammatesJob::kind($held->id, $login)] ?? null,
                'canAskAgain' => ! $isClosed && ! $isOutside && ! $isAsked && $open === 0 && $verdict !== 'approved' && $verdict !== null
                    && $login !== strtolower((string) $held->pull_request_author_login)
                    && ($verdict === 'changes_requested' || $own->contains(fn (array $item): bool => in_array($item['state'], ['fixed', 'answered'], true))),
            ];
        }

        $urgency = fn (array $person): int => $byKey->only(array_merge(...array_column($person['reviews'], 'itemKeys')))->map(fn (array $item): int => FeedbackState::urgency($item['state']) ?? 99)->min() ?? 100;
        usort($people, fn (array $a, array $b): int => [$urgency($a), strtotime((string) ($b['reviews'][0]['at'] ?? $b['askedAt']))] <=> [$urgency($b), strtotime((string) ($a['reviews'][0]['at'] ?? $a['askedAt']))]);

        return $people;
    }

    /**
     * What waits for a person wins over what Yak does.
     *
     * @param  list<FeedbackPerson>  $people
     * @param  list<FeedbackItem>  $items
     * @param  ReviewStatus  $status
     * @param  ReviewRow  $row
     * @param  list<string>  $replyKeys  where the text that waits is no answer to a question
     * @return FeedbackHeadline
     */
    private static function headline(array $people, array $items, array $status, bool $isClosed, array $row, bool $isRead, array $replyKeys): array
    {
        $all = collect($items);
        $make = function (string $kind, array $authors = [], ?string $itemKey = null, ?string $at = null, ?Collection $of = null) use ($all): array {
            $of ??= $all;

            return [
                'kind' => $kind,
                'people' => array_values(array_slice($authors, 0, 3)),
                'itemKey' => $itemKey,
                'count' => $all->whereIn('state', FeedbackState::FOR_YAK)->count(),
                'fixed' => $of->where('state', 'fixed')->count(),
                'answered' => $of->where('state', 'answered')->count(),
                'at' => $at,
            ];
        };

        if ($isClosed) {
            return $make('closed');
        }

        $urgent = $all->filter(fn (array $item): bool => FeedbackState::urgency($item['state']) !== null)->sortBy(fn (array $item): int => (int) FeedbackState::urgency($item['state']))->first();

        if ($urgent !== null) {
            $with = $urgent['clash'] === null ? [$urgent['author']] : $all->where('clash', $urgent['clash'])->pluck('author')->unique('login')->values()->all();

            return $make($urgent['state'] === 'answer' && in_array($urgent['key'], $replyKeys, true) ? 'reply' : $urgent['state'], $with, $urgent['key']);
        }

        // Somebody who asked for changes holds the merge back, and what is left to do about that is said below.
        if (($status['tone'] === 'you' && $status['key'] !== 'reply') || $status['hasOpenQuestion']) {
            return $make('status');
        }

        $working = $all->whereIn('state', FeedbackState::FOR_YAK);

        if ($working->isNotEmpty()) {
            return $make('working', $working->pluck('author')->unique('login')->values()->all(), $working->sortBy(fn (array $item): int => in_array($item['state'], ['fixing', 'writing', 'posting'], true) ? 0 : 1)->first()['key'] ?? null);
        }

        if ($status['tone'] === 'work') {
            return $make('status');
        }

        $toAsk = array_find($people, fn (array $person): bool => $person['canAskAgain']);

        if ($toAsk !== null) {
            return $make('ask_again', [$toAsk['author']], of: $all->filter(fn (array $item): bool => $item['author']['login'] === $toAsk['author']['login']));
        }

        $asked = array_values(array_filter($people, fn (array $person): bool => $person['isAsked']));

        if ($asked !== []) {
            return $make($asked[0]['reviews'] === [] ? 'asked' : 'asked_again', array_column($asked, 'author'), at: $asked[0]['askedAt']);
        }

        $approved = array_values(array_filter($people, fn (array $person): bool => $person['verdict'] === 'approved'));

        if ($approved !== [] && ! array_any($people, fn (array $person): bool => $person['verdict'] === 'changes_requested')) {
            return $make('approved', array_column($approved, 'author'));
        }

        // Before GitHub answered once, nobody knows whether somebody looked.
        return $make($isRead && $people === [] && $row['teammates'] === [] && $status['people']['canAssign'] ? 'nobody' : 'status');
    }

    /**
     * What the conversation shows: one entry for each review and each comment on the pull request, however many comments
     * it has, one line per commit that fixed what somebody asked, and one when somebody was asked to look again.
     *
     * @param  list<FeedbackSubject>  $subjects
     * @param  list<FeedbackItem>  $items
     * @param  Collection<int, PrTeammateReview>  $reviews
     * @param  list<FeedbackPerson>  $people
     * @return list<FeedbackEvent>
     */
    private static function events(array $subjects, array $items, Collection $reviews, array $people, string $url): array
    {
        $byKey = collect($items)->keyBy('key');
        $events = [];
        $shown = [];

        foreach ($people as $person) {
            foreach ($person['reviews'] as $said) {
                if ($said['at'] === null) {
                    continue;
                }

                $textKey = array_find($said['itemKeys'], fn (string $key): bool => ($byKey->get($key)['kind'] ?? 'line') !== 'line');
                $lineKeys = array_values(array_diff($said['itemKeys'], [$textKey]));
                $shown[] = $said['key'];
                $events[] = self::event("feedback-{$said['key']}", 'reviewed', $said['at'], $person['author'],
                    isOutside: $person['isOutside'],
                    verdict: $said['verdict'],
                    url: $said['url'],
                    html: $byKey->get((string) $textKey)['html'] ?? '',
                    // With no comment on a line, the state of the text itself shows.
                    itemKeys: array_slice($lineKeys === [] && $textKey !== null ? [$textKey] : $lineKeys, 0, self::EVENT_COMMENTS),
                    more: max(0, count($lineKeys) - self::EVENT_COMMENTS),
                    total: count($said['itemKeys']),
                );
            }
        }

        // Somebody who comes back answers in an old talk: the entry has only what is new.
        foreach ($reviews->where('state', 'commented') as $review) {
            if (in_array("review:{$review->id}", $shown, true) || $review->submitted_at === null) {
                continue;
            }

            $new = [];
            $keys = [];

            foreach ($subjects as $subject) {
                foreach ($subject['comments'] as $comment) {
                    if ($comment['reviewId'] === $review->github_review_id && ! $comment['isOwnReply']) {
                        $new[] = $comment['body'];
                        $keys[] = $subject['key'];
                    }
                }
            }

            $author = array_find($people, fn (array $person): bool => strcasecmp($person['author']['login'], $review->author_login) === 0)['author'] ?? null;

            if ($new !== []) {
                $events[] = self::event("feedback-review:{$review->id}", 'reviewed', $review->submitted_at->toIso8601String(), $author ?? self::authors([$review->author_login], null)[strtolower($review->author_login)], verdict: 'commented', url: $review->url, html: self::html(implode("\n\n", $new)), itemKeys: array_slice(array_values(array_unique($keys)), 0, self::EVENT_COMMENTS), total: count($new));
            }
        }

        $fixes = [];

        foreach ($subjects as $subject) {
            if ($subject['last']?->status === 'fixed' && $subject['last']->sha !== null) {
                $fixes[$subject['last']->sha . '|' . strtolower($subject['author'])][] = $subject;
            }
        }

        foreach ($fixes as $group => $fixed) {
            [$sha] = explode('|', $group);
            $author = $byKey->get($fixed[0]['key'])['author'] ?? self::authors([$fixed[0]['author']], null)[strtolower($fixed[0]['author'])];
            $events[] = self::event("feedback-fixed-{$group}", 'fixed', collect($fixed)->map(fn (array $subject): ?CarbonInterface => $subject['last']->updated_at)->max()?->toIso8601String(), $author,
                count: count($fixed),
                total: collect($items)->filter(fn (array $item): bool => $item['author']['login'] === $author['login'])->count(),
                itemKeys: array_column($fixed, 'key'),
                sha: substr($sha, 0, 7),
                commitUrl: "{$url}/commits/{$sha}",
            );
        }

        foreach ($people as $person) {
            if ($person['isAsked'] && $person['askedAt'] !== null && $person['reviews'] !== []) {
                $events[] = self::event("feedback-asked-{$person['author']['login']}-" . strtotime($person['askedAt']), 'asked_again', $person['askedAt'], $person['author']);
            }
        }

        return $events;
    }

    /**
     * @param  'reviewed'|'fixed'|'asked_again'  $kind
     * @param  FeedbackAuthor  $author
     * @param  list<string>  $itemKeys
     * @return FeedbackEvent
     */
    private static function event(string $key, string $kind, ?string $at, array $author, bool $isOutside = false, ?string $verdict = null, ?string $url = null, string $html = '', array $itemKeys = [], int $more = 0, int $count = 0, int $total = 0, ?string $sha = null, ?string $commitUrl = null): array
    {
        return ['key' => $key, 'kind' => $kind, 'at' => (string) $at, 'author' => $author, 'isOutside' => $isOutside, 'verdict' => $verdict, 'url' => $url, 'html' => $html, 'itemKeys' => $itemKeys, 'more' => $more, 'count' => $count, 'total' => $total, 'sha' => $sha, 'commitUrl' => $commitUrl];
    }

    /**
     * Who the people are, by login in lower case: the first name of everyone who uses Yak, the login of anybody else.
     *
     * @param  array<string>  $logins
     * @return array<string, FeedbackAuthor>
     */
    public static function authors(array $logins, ?User $viewer): array
    {
        $logins = array_values(array_unique(array_map(strval(...), $logins)));
        $names = ReviewStatusData::names($logins);
        $users = $logins === [] ? new Collection : User::query()->whereIn(DB::raw('lower(github_login)'), array_map(strtolower(...), $logins))->get()->keyBy(fn (User $user): string => strtolower((string) $user->github_login));
        $authors = [];

        foreach ($logins as $login) {
            $user = $users->get(strtolower($login));
            $isYak = self::isYak($login);
            $authors[strtolower($login)] ??= [
                'login' => $login,
                'name' => $isYak ? 'Yak' : $names[$login],
                'avatarUrl' => $isYak ? null : ($user === null ? 'https://github.com/' . rawurlencode($login) . '.png?size=96' : $user->profilePhotoUrl()),
                'isViewer' => $viewer !== null && $user?->id === $viewer->id,
            ];
        }

        return $authors;
    }

    /** @return 'approved'|'changes_requested'|'commented'|'dismissed' */
    private static function verdict(string $state): string
    {
        return match ($state) {
            'approved', 'changes_requested', 'dismissed' => $state,
            default => 'commented',
        };
    }

    private static function isYak(string $login): bool
    {
        $bare = fn (string $value): string => strtolower((string) preg_replace('/\[bot\]$/', '', $value));

        return $bare($login) === $bare((string) config('yak.channels.github.app_bot_login'));
    }

    /**
     * The first sentence, with the words of a link or a picture in the place of its Markdown.
     */
    private static function sentence(string $body): string
    {
        $text = (string) preg_replace('/<!--.*?(-->|$)/s', '', $body);
        $text = (string) preg_replace_callback('/(!?)\[([^\]]*)\]\([^)]*\)/', fn (array $link): string => $link[2] !== '' ? $link[2] : ($link[1] === '' ? '' : 'Picture'), $text);

        return ThreadReviewsData::sentence($text);
    }

    /**
     * Text from GitHub, cleaned. A picture becomes a link, so nobody's text loads something from outside by itself.
     */
    private static function html(string $body): string
    {
        return (string) preg_replace_callback('/<img src="([^"]*)" alt="([^"]*)"[^>]*>/', fn (array $image): string => $image[1] === '' ? $image[2] : '<a href="' . $image[1] . '">' . ($image[2] === '' ? 'Picture' : $image[2]) . '</a>', Markdown::toHtml($body));
    }

    /**
     * The end of the diff a comment hangs under, which is the line it is about, with the numbers of the new file.
     *
     * @return list<FeedbackCodeLine>
     */
    private static function code(PrTeammateReviewThread $thread): array
    {
        $lines = [];
        $number = 0;

        foreach (explode("\n", str_replace("\r\n", "\n", (string) $thread->diff_hunk)) as $line) {
            if (preg_match('/^@@ -\d+(?:,\d+)? \+(\d+)/', $line, $start) === 1) {
                $number = (int) $start[1];

                continue;
            }

            if ($line === '' || str_starts_with($line, '\\')) {
                continue;
            }

            $isRemoved = $line[0] === '-';
            $lines[] = ['number' => $isRemoved ? null : $number, 'text' => substr($line, 1), 'change' => $isRemoved ? 'removed' : ($line[0] === '+' ? 'added' : null)];
            $number += $isRemoved ? 0 : 1;
        }

        return array_slice($lines, -self::CODE_LINES);
    }
}
