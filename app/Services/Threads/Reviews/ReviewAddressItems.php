<?php

namespace App\Services\Threads\Reviews;

use App\Channels\GitHub\AppService;
use App\Exceptions\ThreadActionRefused;
use App\Models\PrReviewFinding;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadReviews;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * The open review feedback of the pull requests a thread holds, and the plan an address turn makes of it: Yak's open
 * findings (every placement, also the ones the cap cut), and what teammates who may start Yak asked for in review
 * threads and changes-requested reviews.
 *
 * @phpstan-import-type ReviewRow from ThreadReviews
 *
 * @phpstan-type ReviewItem array{key: string, kind: string, source: string, pr: array{number: int, repo: string, url: string}, holderThreadId: int, severity: ?string, isQuestion: bool, isSuggestion: bool, file: ?string, line: ?int, summary: string, body: string, author: ?string, proof: ?string}
 */
class ReviewAddressItems
{
    /** Statuses after which an earlier plan settled a teammate's item. */
    private const SETTLED = ['fixed', 'wont_fix', 'handled'];

    public function __construct(private readonly ThreadReviews $reviews) {}

    /**
     * The pull requests the thread may address: the ones it (or, for a main thread, a sub-thread) holds as primary.
     *
     * @return list<ReviewRow>
     */
    public function pullRequests(Thread $thread, ?int $number = null): array
    {
        return array_values(array_filter(
            $this->reviews->forThread($thread),
            fn (array $row): bool => $row['isPrimary'] && ($number === null || $row['pullRequest']['number'] === $number),
        ));
    }

    /**
     * Every open item of the thread's pull requests, or of one of them.
     *
     * @param  bool  $mayLookUp  whether GitHub may be asked who a teammate is; a page render never may
     * @return list<ReviewItem>
     */
    public function openItems(Thread $thread, ?int $number = null, bool $mayLookUp = false): array
    {
        $items = [];

        foreach ($this->pullRequests($thread, $number) as $row) {
            array_push($items, ...$this->forPullRequest($thread, $row, $mayLookUp));
        }

        return $items;
    }

    /**
     * How many items an Address button would take on, per pull request URL.
     *
     * @return array<string, int>
     */
    public function counts(Thread $thread): array
    {
        $counts = [];

        foreach ($this->openItems($thread) as $item) {
            $counts[$item['pr']['url']] = ($counts[$item['pr']['url']] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Writes the items into the plan of the running turn. Rows already there keep what Yak decided; an item that is no
     * longer open before it settled leaves the plan as withdrawn.
     *
     * @param  list<ReviewItem>  $items
     * @param  list<string>|null  $pullRequestUrls  the pull requests the items were read for; null for all of them
     * @param  string  $withdrawnReason  what the open question card says about the questions of withdrawn items
     */
    public function syncPlan(Thread $thread, TaskRun $run, array $items, ?array $pullRequestUrls = null, string $withdrawnReason = 'No longer open.'): void
    {
        $existing = ReviewAddressItem::query()->where('task_run_id', $run->id)->get()->keyBy('item_key');

        foreach ($items as $item) {
            if ($existing->has($item['key'])) {
                continue;
            }

            ReviewAddressItem::query()->create([
                'thread_id' => $thread->id,
                'task_run_id' => $run->id,
                'repo' => $item['pr']['repo'],
                'pr_number' => $item['pr']['number'],
                'pr_url' => $item['pr']['url'],
                'item_key' => $item['key'],
                'kind' => $item['kind'],
                'source' => $item['source'],
                'author_login' => $item['author'],
                'severity' => $item['severity'],
                'is_question' => $item['isQuestion'],
                'file_path' => $item['file'],
                'line_number' => $item['line'],
                'summary' => Str::limit($item['summary'], 290),
                'status' => 'queued',
            ]);
        }

        $openKeys = array_column($items, 'key');
        $existing
            ->filter(fn (ReviewAddressItem $row): bool => in_array($row->status, ReviewAddressItem::OPEN_STATUSES, true) && ! in_array($row->item_key, $openKeys, true) && ($pullRequestUrls === null || in_array($row->pr_url, $pullRequestUrls, true)))
            ->each(function (ReviewAddressItem $row) use ($thread, $withdrawnReason): void {
                $row->update(['status' => 'withdrawn', 'why' => $row->why ?? 'No longer open.']);
                app(ReviewQuestionCards::class)->removeFor($thread, $row->item_key, $withdrawnReason);
            });

        ThreadPageRevision::bump($thread->id);
    }

    /**
     * The plan the thread's latest address turn made, or an empty collection.
     *
     * @return Collection<int, ReviewAddressItem>
     */
    public function plan(Thread $thread): Collection
    {
        $runId = ReviewAddressItem::query()->where('thread_id', $thread->id)->max('task_run_id');

        return $runId === null ? new Collection : ReviewAddressItem::query()->where('task_run_id', $runId)->orderBy('id')->get();
    }

    /**
     * The plan row of an item in the thread's latest plan.
     *
     * @throws ThreadActionRefused
     */
    public function find(Thread $thread, string $key): ReviewAddressItem
    {
        return $this->plan($thread)->firstWhere('item_key', $key)
            ?? throw new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, "No item {$key} is on the plan. Call review_items to see the ids.", [], 422);
    }

    /**
     * Records what Yak did with an item.
     *
     * @throws ThreadActionRefused
     */
    public function mark(Thread $thread, string $key, string $status, ?string $sha, ?string $why, bool $asSuggested): ReviewAddressItem
    {
        if (! in_array($status, ReviewAddressItem::MARKS, true)) {
            throw new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, 'status is one of ' . implode(', ', ReviewAddressItem::MARKS) . '.', [], 422);
        }

        $item = $this->find($thread, $key);

        if ($item->taken_off_by_user_id !== null) {
            $name = User::query()->whereKey($item->taken_off_by_user_id)->value('name') ?? 'A person';

            throw new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, "{$name} took {$key} off the plan. Leave it as it is.", [], 422);
        }

        $item->update([
            'status' => $status,
            'sha' => $sha ?? $item->sha,
            'why' => $why === null || trim($why) === '' ? $item->why : Str::limit(trim($why), 290),
            'as_suggested' => $status === 'fixed' && $asSuggested,
        ]);
        ThreadPageRevision::bump($thread->id);

        return $item;
    }

    /**
     * Keeps the text of a reply. A reply on Yak's own review thread posts on its own after the push; a reply to a
     * teammate waits for a person's click.
     *
     * @throws ThreadActionRefused
     */
    public function queueReply(Thread $thread, string $key, string $body): ReviewAddressItem
    {
        $item = $this->find($thread, $key);
        $body = trim($body);

        if ($body === '') {
            throw new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, 'The reply is empty.', [], 422);
        }

        if ($item->reply_status === 'posted') {
            throw new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, "The reply on {$key} is already posted.", [], 422);
        }

        $item->update(['reply_body' => Str::limit($body, 4000), 'reply_status' => 'ready', 'reply_error' => null]);
        ThreadPageRevision::bump($thread->id);

        return $item;
    }

    /**
     * A person takes an item Yak has not reached off the plan.
     *
     * @throws ThreadActionRefused
     */
    public function takeOff(ReviewAddressItem $item, User $person): void
    {
        if ($item->status !== 'queued') {
            throw new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, 'Yak has already started on this item.', [], 422);
        }

        $item->update(['status' => 'skipped', 'taken_off_by_user_id' => $person->id, 'why' => "Taken off the plan by {$person->name}."]);
        ThreadPageRevision::bump($item->thread_id);
    }

    /**
     * Whether a teammate may start Yak on the repository: a linked Yak account, or write access on GitHub. A page render
     * reads only what is cached; the address turn may ask GitHub.
     */
    public function mayStartYak(string $repoFullName, string $login, bool $mayLookUp): bool
    {
        if (User::query()->whereRaw('lower(github_login) = ?', [strtolower($login)])->exists()) {
            return true;
        }

        $key = 'review-address-may-start:' . strtolower("{$repoFullName}:{$login}");
        $cached = Cache::get($key);

        if (is_bool($cached) || ! $mayLookUp) {
            return $cached === true;
        }

        $installationId = (int) config('yak.channels.github.installation_id');

        if ($installationId <= 0) {
            return false;
        }

        try {
            $verdict = GitHubWriteAccess::grantsWrite(app(AppService::class)->collaboratorPermission($installationId, $repoFullName, $login, isTimeBounded: true));
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        Cache::put($key, $verdict, now()->addMinutes(30));

        return $verdict;
    }

    /**
     * @param  ReviewRow  $row
     * @return list<ReviewItem>
     */
    private function forPullRequest(Thread $thread, array $row, bool $mayLookUp): array
    {
        $pr = ['number' => $row['pullRequest']['number'], 'repo' => $row['pullRequest']['repo'], 'url' => $row['pullRequest']['url']];
        $items = [];

        foreach ($this->reviews->openFindings($pr['url']) as $finding) {
            $items[] = [
                'key' => "finding:{$finding->id}",
                'kind' => ReviewAddressItem::KIND_FINDING,
                'source' => $finding->source === PrReviewFinding::SOURCE_DEEP ? 'deep' : 'yak',
                'pr' => $pr,
                'holderThreadId' => $row['threadId'],
                'severity' => $finding->severity,
                'isQuestion' => $finding->is_question,
                'isSuggestion' => $finding->is_suggestion,
                'file' => $finding->file_path,
                'line' => $finding->line_number,
                'summary' => self::firstLine($finding->body),
                'body' => $finding->body,
                'author' => null,
                'proof' => $finding->proof_status,
            ];
        }

        $settled = ReviewAddressItem::query()->where('pr_url', $pr['url'])->where('source', 'teammate')->whereIn('status', self::SETTLED)->get()->groupBy('item_key');
        $repoFullName = Repository::githubNameFor($pr['repo']);
        $mayStartByLogin = [];
        $mayStart = function (string $login) use ($repoFullName, $mayLookUp, &$mayStartByLogin): bool {
            return $mayStartByLogin[strtolower($login)] ??= $this->mayStartYak($repoFullName, $login, $mayLookUp);
        };

        foreach (PrTeammateReviewThread::query()->where('pr_url', $pr['url'])->where('is_resolved', false)->orderBy('id')->get() as $teammateThread) {
            $key = "thread:{$teammateThread->id}";
            // From when the item entered a plan: a comment after that is one Yak has not seen, whenever it settled.
            $lastSettled = $settled->get($key)?->max('created_at');

            if (! $mayStart($teammateThread->author_login)) {
                continue;
            }

            // Only what people who may start Yak wrote reaches the agent; other replies in the thread are left out.
            $comments = array_values(array_filter($teammateThread->comments, fn (array $comment): bool => $mayStart($comment['author'])));
            $lastCommentAt = collect($comments)->pluck('createdAt')->filter()->max();

            if ($lastSettled !== null && ($lastCommentAt === null || Carbon::parse($lastCommentAt)->lessThanOrEqualTo($lastSettled))) {
                continue;
            }

            $items[] = [
                'key' => $key,
                'kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD,
                'source' => 'teammate',
                'pr' => $pr,
                'holderThreadId' => $row['threadId'],
                'severity' => null,
                'isQuestion' => false,
                'isSuggestion' => false,
                'file' => $teammateThread->file_path,
                'line' => $teammateThread->line_number,
                'summary' => self::firstLine($teammateThread->body),
                'body' => collect($comments)->map(fn (array $comment): string => "{$comment['author']}: {$comment['body']}")->implode("\n"),
                'author' => $teammateThread->author_login,
                'proof' => null,
            ];
        }

        // A comment review leaves a teammate's standing state as it was, as on GitHub.
        $latestByAuthor = PrTeammateReview::query()->where('pr_url', $pr['url'])->where('state', '!=', 'commented')->orderBy('id')->get()->keyBy(fn (PrTeammateReview $review): string => strtolower($review->author_login));

        foreach ($latestByAuthor as $review) {
            $key = "review:{$review->id}";

            if ($review->state !== 'changes_requested' || trim((string) $review->body) === '' || $settled->has($key) || ! $mayStart($review->author_login)) {
                continue;
            }

            $items[] = [
                'key' => $key,
                'kind' => ReviewAddressItem::KIND_TEAMMATE_REVIEW,
                'source' => 'teammate',
                'pr' => $pr,
                'holderThreadId' => $row['threadId'],
                'severity' => null,
                'isQuestion' => false,
                'isSuggestion' => false,
                'file' => null,
                'line' => null,
                'summary' => self::firstLine((string) $review->body),
                'body' => (string) $review->body,
                'author' => $review->author_login,
                'proof' => null,
            ];
        }

        return $items;
    }

    private static function firstLine(string $body): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/```.*?```/s', ' ', str_replace(['**', '__'], '', $body))));

        return Str::limit(preg_match('/^(.+?[.!?])(?:\s|$)/u', $text, $first) === 1 ? $first[1] : $text, 200);
    }
}
