<?php

namespace App\Services\Threads\Reviews;

use App\Channels\GitHub\AllowedPeople;
use App\Enums\FeedbackIntent;
use App\Models\PrTeammateComment;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Support\Markdown;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What people other than Yak said on a pull request, as one list: the text of each review, each review thread and each
 * comment on the pull request itself, with what it asks for and whether it is settled. The loop and the pages both read
 * it, so they never disagree. Reads stored data only.
 *
 * @phpstan-type FeedbackComment array{id: int, author: string, body: string, url: ?string, createdAt: ?string, isPermitted: bool, isOwnReply: bool, reviewId: ?int}
 * @phpstan-type FeedbackSubject array{
 *     key: string,
 *     kind: string,
 *     row: PrTeammateReview|PrTeammateReviewThread|PrTeammateComment,
 *     author: string,
 *     isPermitted: bool,
 *     reviewId: ?int,
 *     file: ?string,
 *     line: ?int,
 *     url: ?string,
 *     at: ?Carbon,
 *     body: string,
 *     comments: non-empty-list<FeedbackComment>,
 *     intent: ?FeedbackIntent,
 *     clash: ?string,
 *     isResolved: bool,
 *     isSettled: bool,
 *     isPressed: bool,
 *     last: ?ReviewAddressItem,
 * }
 */
class TeammateFeedback
{
    /** Statuses after which an earlier plan settled an item. */
    public const SETTLED = ['fixed', 'wont_fix', 'handled'];

    /**
     * Characters that show nothing: control and format characters (also the tag characters that can spell out a hidden
     * sentence), variation selectors, and the fillers and other characters that Unicode lets a font leave out.
     */
    private const INVISIBLE = '/(?![\n\t])[\p{Cc}\p{Cf}\p{Co}\p{Cn}]|[\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0000}-\x{E0FFF}]/u';

    /**
     * Everything with a text, the oldest first.
     *
     * @param  bool  $mayLookUp  whether GitHub may be asked who a person is; a page render never may
     * @return list<FeedbackSubject>
     */
    public function subjects(string $prUrl, string $repo, bool $mayLookUp = false): array
    {
        return $this->subjectsOfEach([$prUrl => $repo], $mayLookUp)[$prUrl];
    }

    /**
     * {@see subjects()} of several pull requests, read with the same few queries as one.
     *
     * @param  array<string, string>  $repos  the repository by pull request URL
     * @return array<string, list<FeedbackSubject>> by pull request URL
     */
    public function subjectsOfEach(array $repos, bool $mayLookUp = false): array
    {
        $urls = array_keys($repos);
        $names = Repository::query()->whereIn('slug', array_unique($repos))->pluck('github_full_name', 'slug');
        $verdicts = [];
        $replies = PostedReplies::onEach($urls);
        $threads = PrTeammateReviewThread::query()->whereIn('pr_url', $urls)->orderBy('id')->get()->groupBy('pr_url');
        $reviews = PrTeammateReview::query()->whereIn('pr_url', $urls)->orderBy('id')->get()->groupBy('pr_url');
        $comments = PrTeammateComment::query()->whereIn('pr_url', $urls)->orderBy('id')->get()->groupBy('pr_url');
        $subjects = [];

        foreach ($repos as $url => $repo) {
            $repoFullName = (string) ($names->get($repo) ?: $repo);
            $mayStart = function (?int $githubId, string $login, ?string $type, ?bool $storedVerdict) use ($repoFullName, $mayLookUp, &$verdicts): bool {
                return $verdicts["{$repoFullName}:{$githubId}"] ??= $this->mayStart($repoFullName, $githubId, $login, $type, $storedVerdict, $mayLookUp);
            };
            $subjects[$url] = self::subjectsIn($threads->get($url, new Collection), $reviews->get($url, new Collection), $comments->get($url, new Collection), $replies[$url], $mayStart);
        }

        return $this->withDecisions($subjects);
    }

    /**
     * @param  Collection<int, PrTeammateReviewThread>  $threads
     * @param  Collection<int, PrTeammateReview>  $reviews
     * @param  Collection<int, PrTeammateComment>  $comments
     * @param  Closure(?int, string, ?string, ?bool): bool  $mayStart
     * @return list<FeedbackSubject>
     */
    private static function subjectsIn(Collection $threads, Collection $reviews, Collection $comments, PostedReplies $replies, Closure $mayStart): array
    {
        $subjects = [];

        foreach ($threads as $thread) {
            $isPermitted = $mayStart($thread->author_github_id, $thread->author_login, $thread->comments[0]['authorType'] ?? null, $thread->author_permitted);
            $talk = array_map(fn (array $comment): array => [
                'id' => (int) $comment['id'],
                'author' => $comment['author'],
                'body' => $comment['body'],
                'url' => $comment['url'] ?? null,
                'createdAt' => $comment['createdAt'] ?? null,
                'isPermitted' => $mayStart($comment['authorId'] ?? null, $comment['author'], $comment['authorType'] ?? null, $comment['authorPermitted'] ?? null),
                'isOwnReply' => $replies->has((int) $comment['id'], $comment['author'], $comment['body']),
                'reviewId' => $comment['reviewId'] ?? null,
            ], $thread->comments);

            if ($talk === []) {
                continue;
            }

            $subjects[] = self::subject("thread:{$thread->id}", ReviewAddressItem::KIND_TEAMMATE_THREAD, $thread, $isPermitted, $thread->github_review_id, $talk, $thread->commented_at, $thread->is_resolved);
        }

        foreach ($reviews as $review) {
            if (trim((string) $review->body) === '') {
                continue;
            }

            $isPermitted = $mayStart($review->author_github_id, $review->author_login, null, $review->author_permitted);
            $subjects[] = self::subject("review:{$review->id}", ReviewAddressItem::KIND_TEAMMATE_REVIEW, $review, $isPermitted, $review->github_review_id, [self::onlyComment($review->github_review_id, $review->author_login, (string) $review->body, $review->url, $review->submitted_at, $isPermitted, $review->github_review_id)], $review->submitted_at, self::isSuperseded($review, $reviews));
        }

        foreach ($comments as $comment) {
            if ($replies->has($comment->github_comment_id, $comment->author_login, $comment->body)) {
                continue;
            }

            $isPermitted = $mayStart($comment->author_github_id, $comment->author_login, null, $comment->author_permitted);
            $subjects[] = self::subject("comment:{$comment->id}", ReviewAddressItem::KIND_TEAMMATE_COMMENT, $comment, $isPermitted, null, [self::onlyComment($comment->github_comment_id, $comment->author_login, $comment->body, $comment->url, $comment->commented_at, $isPermitted, null)], $comment->commented_at, false);
        }

        return $subjects;
    }

    /**
     * @return FeedbackSubject|null
     */
    public function find(string $prUrl, string $repo, string $key): ?array
    {
        return array_find($this->subjects($prUrl, $repo), fn (array $subject): bool => $subject['key'] === $key);
    }

    /**
     * Whether Yak may work on it by itself: a clear request or a question of somebody who may start Yak, or what a
     * person pressed. Two people who want different things wait for a person.
     *
     * @param  FeedbackSubject  $subject
     */
    public static function isForYak(array $subject): bool
    {
        if ($subject['isPressed']) {
            return $subject['isPermitted'] || filled($subject['last']?->released_text);
        }

        return $subject['isPermitted'] && $subject['clash'] === null && in_array($subject['intent'], [FeedbackIntent::Request, FeedbackIntent::Question], true);
    }

    /**
     * What Yak may read of it: only what people wrote who may start Yak, or the text a person saw when they let Yak fix
     * what somebody from outside asked for.
     *
     * @param  FeedbackSubject  $subject
     */
    public static function textForYak(array $subject): string
    {
        $lines = array_map(fn (array $comment): string => "{$comment['author']}: {$comment['body']}", self::permittedComments($subject));
        $released = $subject['last']?->released_text;

        return implode("\n", $subject['isPermitted'] || $released === null ? $lines : ["{$subject['author']}: {$released}", ...$lines]);
    }

    /**
     * @param  FeedbackSubject  $subject
     * @return list<FeedbackComment>
     */
    public static function permittedComments(array $subject): array
    {
        return array_values(array_filter($subject['comments'], fn (array $comment): bool => $comment['isPermitted']));
    }

    /**
     * The words a person sees of a comment. HTML comments, tags and link targets do not show on the page, so they are left
     * out here as well, and so are characters that nobody sees: a press of a person releases what they read and nothing
     * behind it.
     */
    public static function shownText(string $body): string
    {
        $text = html_entity_decode(strip_tags(Markdown::toHtml($body)), ENT_QUOTES | ENT_HTML5);

        return trim((string) preg_replace(self::INVISIBLE, '', $text));
    }

    /**
     * The first sentence of a comment in Yak's lists. What somebody from outside wrote gives only the released text.
     *
     * @param  FeedbackSubject  $subject
     */
    public static function summary(array $subject): string
    {
        $text = $subject['isPermitted'] ? $subject['body'] : $subject['last']?->released_text;

        return ReviewAddressItems::firstLine($text ?? self::shownText($subject['body']));
    }

    /**
     * The mark of a text a person read. A press that carries another one is about a text that changed since.
     */
    public static function textHash(string $text): string
    {
        return sha1(trim($text));
    }

    /**
     * @param  non-empty-list<FeedbackComment>  $comments
     * @return FeedbackSubject
     */
    private static function subject(string $key, string $kind, PrTeammateReview|PrTeammateReviewThread|PrTeammateComment $row, bool $isPermitted, ?int $reviewId, array $comments, mixed $at, bool $isResolved): array
    {
        return [
            'key' => $key,
            'kind' => $kind,
            'row' => $row,
            'author' => $row->author_login,
            'isPermitted' => $isPermitted,
            'reviewId' => $reviewId,
            'file' => $row instanceof PrTeammateReviewThread ? $row->file_path : null,
            'line' => $row instanceof PrTeammateReviewThread ? $row->line_number : null,
            'url' => $row->url,
            'at' => $at === null ? null : Carbon::parse($at),
            'body' => (string) $row->body,
            'comments' => $comments,
            'intent' => $row->intent,
            'clash' => $row->clash,
            'isResolved' => $isResolved,
            'isSettled' => false,
            'isPressed' => false,
            'last' => null,
        ];
    }

    /**
     * @return FeedbackComment
     */
    private static function onlyComment(int $id, string $author, string $body, ?string $url, mixed $at, bool $isPermitted, ?int $reviewId): array
    {
        return ['id' => $id, 'author' => $author, 'body' => $body, 'url' => $url, 'createdAt' => $at === null ? null : Carbon::parse($at)->toIso8601String(), 'isPermitted' => $isPermitted, 'isOwnReply' => false, 'reviewId' => $reviewId];
    }

    /**
     * Adds what the plans and the people decided about each one.
     *
     * @param  array<string, list<FeedbackSubject>>  $subjectsByUrl
     * @return array<string, list<FeedbackSubject>>
     */
    private function withDecisions(array $subjectsByUrl): array
    {
        $items = ReviewAddressItem::query()->whereIn('pr_url', array_keys(array_filter($subjectsByUrl)))->where('source', 'teammate')->lastWordLast()->get()->groupBy('pr_url');
        $decided = [];

        foreach ($subjectsByUrl as $url => $subjects) {
            $decided[$url] = self::decided($subjects, $items->get($url, new Collection));
        }

        return $decided;
    }

    /**
     * @param  list<FeedbackSubject>  $subjects
     * @param  Collection<int, ReviewAddressItem>  $items  those of the pull request, the last word last
     * @return list<FeedbackSubject>
     */
    private static function decided(array $subjects, Collection $items): array
    {
        $words = $items->keyBy('item_key');
        $settled = $items->whereIn('status', self::SETTLED)->groupBy('item_key');
        $clashing = array_count_values(array_filter(array_map(fn (array $subject): ?string => $subject['isResolved'] ? null : $subject['clash'], $subjects)));

        return array_map(function (array $subject) use ($words, $settled, $clashing): array {
            $last = $words->get($subject['key']);
            // From when the item entered a plan: a comment after that is one Yak has not seen, whenever it settled.
            $settledAt = $settled->get($subject['key'])?->max('created_at');
            $isPressed = $last?->request === 'fix' && in_array($last->status, ReviewAddressItem::OPEN_STATUSES, true);

            return [
                ...$subject,
                'last' => $last,
                'isPressed' => $isPressed,
                'intent' => $isPressed ? FeedbackIntent::Request : $subject['intent'],
                'clash' => $isPressed || $subject['clash'] === null || ($clashing[$subject['clash']] ?? 0) < 2 ? null : $subject['clash'],
                'isSettled' => ! $isPressed && $settledAt !== null && ! self::hasNewComment($subject, Carbon::parse($settledAt)),
            ];
        }, $subjects);
    }

    /**
     * @param  FeedbackSubject  $subject
     */
    private static function hasNewComment(array $subject, Carbon $since): bool
    {
        return $subject['kind'] === ReviewAddressItem::KIND_TEAMMATE_THREAD && self::lastSaidAt($subject)?->greaterThan($since) === true;
    }

    /**
     * When the newest comment that Yak stored was written. A decision of a person counts up to there: a comment that GitHub
     * has and Yak does not know yet is one they did not see.
     *
     * @param  FeedbackSubject  $subject
     */
    public static function lastSaidAt(array $subject): ?Carbon
    {
        $at = collect($subject['comments'])->filter(fn (array $comment): bool => $comment['isPermitted'] && ! $comment['isOwnReply'])->pluck('createdAt')->filter()->max();

        return $at === null ? null : Carbon::parse($at);
    }

    /**
     * A dismissed review, or one its author has replaced: an approval takes back what they said before, and a new
     * request for changes replaces the last one. A comment leaves a standing review as it is, as on GitHub.
     *
     * @param  Collection<int, PrTeammateReview>  $reviews
     */
    private static function isSuperseded(PrTeammateReview $review, Collection $reviews): bool
    {
        return $review->state === 'dismissed' || $reviews->contains(fn (PrTeammateReview $later): bool => $later->id > $review->id
            && strcasecmp($later->author_login, $review->author_login) === 0
            && ($later->state === 'approved' || ($review->state === 'changes_requested' && $later->state !== 'commented')));
    }

    /**
     * Whether a person may start Yak on the repository, by the numeric GitHub id a sync stored. A row without one, and a
     * bot, never may. Asking GitHub is only for a queued job; a page reads what is known, and falls back to the verdict
     * the sync stored, which it shows and never acts on.
     */
    private function mayStart(string $repoFullName, ?int $githubId, string $login, ?string $type, ?bool $storedVerdict, bool $mayLookUp): bool
    {
        if ($githubId === null || $githubId <= 0) {
            return false;
        }

        $user = ['login' => $login, 'id' => $githubId, 'type' => $type ?? 'User'];
        $people = app(AllowedPeople::class);

        return $mayLookUp ? $people->permits($repoFullName, $user) : ($people->knownToPermit($repoFullName, $user) ?? $storedVerdict === true);
    }
}
