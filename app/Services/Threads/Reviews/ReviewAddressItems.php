<?php

namespace App\Services\Threads\Reviews;

use App\Channels\GitHub\AllowedPeople;
use App\Exceptions\ThreadActionRefused;
use App\Models\PrReviewFinding;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The open review feedback of the pull requests a thread holds, and the plan an address turn makes of it: Yak's open
 * findings (every placement, also the ones the cap cut), and what teammates who may start Yak asked for in review
 * threads and changes-requested reviews.
 *
 * @phpstan-import-type ReviewRow from ThreadReviews
 *
 * @phpstan-type ReviewItem array{key: string, kind: string, source: string, pr: array{number: int, repo: string, url: string}, holderThreadId: int, severity: ?string, isQuestion: bool, isSuggestion: bool, file: ?string, line: ?int, summary: string, body: string, author: ?string, commentAuthors: list<string>, proof: ?string}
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
     * What teammates left open on the given pull requests, also on one that another thread owns: for a page to show.
     *
     * @param  list<ReviewRow>  $rows
     * @return list<ReviewItem>
     */
    public function openTeammateItems(Thread $thread, array $rows): array
    {
        $items = array_merge(...array_map(fn (array $row): array => $this->forPullRequest($thread, $row, false), $rows));

        return array_values(array_filter($items, fn (array $item): bool => $item['source'] === 'teammate'));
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
     * longer open before it settled leaves the plan as withdrawn, unless a person pressed it: a revert is of a settled item.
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

        $this->rememberAuthors($run, $items);
        $openKeys = array_column($items, 'key');
        $existing
            ->filter(fn (ReviewAddressItem $row): bool => $row->request === null && in_array($row->status, ReviewAddressItem::OPEN_STATUSES, true) && ! in_array($row->item_key, $openKeys, true) && ($pullRequestUrls === null || in_array($row->pr_url, $pullRequestUrls, true)))
            ->each(function (ReviewAddressItem $row) use ($thread, $withdrawnReason): void {
                $row->update(['status' => 'withdrawn', 'why' => $row->why ?? 'No longer open.']);
                app(ReviewQuestionCards::class)->removeFor($thread, $row->item_key, $withdrawnReason);
            });

        ThreadPageRevision::bump($thread->id);
    }

    /**
     * Adds who wrote the comments the turn is given to its plan rows. Nobody leaves the list: a comment that is deleted
     * or edited later still told Yak what to do.
     *
     * @param  list<ReviewItem>  $items
     */
    public function rememberAuthors(TaskRun $run, array $items): void
    {
        $rows = ReviewAddressItem::query()->where('task_run_id', $run->id)->where('source', 'teammate')->get()->keyBy('item_key');

        foreach ($items as $item) {
            $row = $rows->get($item['key']);
            $row?->update(['comment_authors' => array_values(array_unique([...($row->comment_authors ?? []), ...$item['commentAuthors']]))]);
        }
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
    public function mark(Thread $thread, string $key, string $status, ?string $sha, ?string $why, bool $asSuggested, mixed $choice = null): ReviewAddressItem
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
            'choice' => self::keepOptions(self::choice($choice), $item->choice) ?? $item->choice,
        ]);
        ThreadPageRevision::bump($thread->id);

        if ($item->kind === ReviewAddressItem::KIND_FINDING && in_array($status, ['fixed', 'handled', 'wont_fix'], true)) {
            $this->withdrawQuestionsAbout($thread, $item);
        }

        return $item;
    }

    /**
     * Nobody has to answer a question about a problem that Yak has settled, also when an earlier review raised it.
     */
    private function withdrawQuestionsAbout(Thread $thread, ReviewAddressItem $item): void
    {
        foreach ([$item->subjectId(), ...PrReviewFinding::earlierIds($item->subjectId(), PrReviewFinding::repeatsOf($item->pr_url))] as $id) {
            app(ReviewQuestionCards::class)->removeFor($thread, "finding:{$id}", 'The finding is settled.');
        }
    }

    /**
     * A switched choice that names only its label keeps the options it had, with the earlier pick among them, so a
     * person can switch back.
     *
     * @param  array{label: string, reason: string, options: list<array{label: string, description: string}>}|null  $choice
     * @param  array{label: string, reason: string, options: list<array{label: string, description: string}>}|null  $earlier
     * @return array{label: string, reason: string, options: list<array{label: string, description: string}>}|null
     */
    private static function keepOptions(?array $choice, ?array $earlier): ?array
    {
        if ($choice === null || $earlier === null || $choice['options'] !== []) {
            return $choice;
        }

        $options = [['label' => $earlier['label'], 'description' => $earlier['reason']], ...$earlier['options']];

        return [...$choice, 'options' => array_values(array_filter($options, fn (array $option): bool => $option['label'] !== $choice['label']))];
    }

    /**
     * What Yak picked between real alternatives: the label and reason it chose, and the options it left. Anything
     * else is dropped.
     *
     * @return array{label: string, reason: string, options: list<array{label: string, description: string}>}|null
     */
    private static function choice(mixed $choice): ?array
    {
        if (! is_array($choice) || ! is_string($choice['label'] ?? null) || trim($choice['label']) === '') {
            return null;
        }

        $options = [];

        foreach ((array) ($choice['options'] ?? []) as $option) {
            if (is_array($option) && is_string($option['label'] ?? null) && trim($option['label']) !== '') {
                $options[] = ['label' => Str::limit(trim($option['label']), 80, ''), 'description' => Str::limit(trim((string) ($option['description'] ?? '')), 300)];
            }
        }

        return ['label' => Str::limit(trim($choice['label']), 80, ''), 'reason' => Str::limit(trim((string) ($choice['reason'] ?? '')), 300), 'options' => array_slice($options, 0, 4)];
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
     * A person's press on an item: a row that waits for the next fix turn, which takes it into its plan. `fix` needs an
     * open item or one the loop left; `revert` a settled item with a commit; `option:<label>` a settled item that
     * carries a choice and one of its other options. Pressing the same thing again keeps the one row.
     *
     * @throws ThreadActionRefused
     */
    public function request(Thread $thread, User $person, string $prUrl, string $key, string $request): ReviewAddressItem
    {
        return DB::transaction(function () use ($thread, $person, $prUrl, $key, $request): ReviewAddressItem {
            Thread::query()->whereKey($thread->id)->lockForUpdate()->first();

            $waiting = $this->waitingRequest($thread, $key);

            if ($waiting !== null) {
                return $waiting->request === $request ? $waiting : throw self::refused('Another request waits for this item. Undo it first.');
            }

            $prior = ReviewAddressItem::query()->where('thread_id', $thread->id)->where('item_key', $key)->latest('id')->first();
            $isSettled = $prior !== null && ! in_array($prior->status, ReviewAddressItem::OPEN_STATUSES, true);
            $attributes = [];

            if ($prior !== null && $prior->pr_url !== $prUrl) {
                throw self::refused('That item belongs to another pull request.');
            }

            if ($request === 'revert') {
                if (! $isSettled || $prior->sha === null || $prior->status !== 'fixed') {
                    throw self::refused('Only a fix with a commit can be reverted.');
                }
            } elseif (str_starts_with($request, 'option:')) {
                $labels = array_column($prior->choice['options'] ?? [], 'label');

                if (! $isSettled || ! in_array(substr($request, 7), $labels, true)) {
                    throw self::refused('Yak made no choice on this item that has that option.');
                }
            } elseif ($request === 'fix') {
                $open = collect($this->openItems($thread))->firstWhere('key', $key);

                // A person may overrule Yak on an item it decided to leave.
                $isLeft = $prior !== null && in_array($prior->status, ['wont_fix', 'handled', 'skipped', 'held'], true);

                if (! $isLeft && ($open === null || $open['pr']['url'] !== $prUrl)) {
                    throw self::refused('This item is not open any more.');
                }

                if ($prior !== null && $prior->task_run_id !== null && in_array($prior->status, ['queued', 'fixing'], true) && ThreadTurns::activeTurn($thread)?->id === $prior->task_run_id) {
                    throw self::refused('Yak is already working on this item.');
                }

                $attributes = $open === null ? [] : ['repo' => $open['pr']['repo'], 'pr_number' => $open['pr']['number'], 'pr_url' => $open['pr']['url'], 'kind' => $open['kind'], 'source' => $open['source'], 'author_login' => $open['author'], 'severity' => $open['severity'], 'is_question' => $open['isQuestion'], 'file_path' => $open['file'], 'line_number' => $open['line'], 'summary' => Str::limit($open['summary'], 290)];
            } else {
                throw self::refused('Yak does not know that request.');
            }

            return ReviewAddressItem::query()->create([
                ...($prior === null ? [] : $prior->only(['repo', 'pr_number', 'pr_url', 'kind', 'source', 'author_login', 'severity', 'is_question', 'file_path', 'line_number', 'summary', 'sha', 'choice'])),
                ...$attributes,
                'thread_id' => $thread->id,
                'item_key' => $key,
                'task_run_id' => null,
                'status' => 'queued',
                'request' => $request,
                'requested_by_user_id' => $person->id,
            ]);
        });
    }

    /**
     * Takes back a press the next fix turn has not taken up.
     *
     * @throws ThreadActionRefused
     */
    public function undo(Thread $thread, string $key): void
    {
        $waiting = $this->waitingRequest($thread, $key) ?? throw self::refused('Yak has already started on this item.');
        $waiting->delete();
        ThreadPageRevision::bump($thread->id);
    }

    /**
     * Settles an item as not to be fixed, as a person's decision. The row stands in for Yak's own "won't fix": the
     * loop leaves the item alone, and a finding's thread is answered and resolved by a job.
     *
     * @throws ThreadActionRefused
     */
    public function dismiss(Thread $thread, User $person, string $prUrl, string $key): ReviewAddressItem
    {
        return DB::transaction(function () use ($thread, $person, $prUrl, $key): ReviewAddressItem {
            Thread::query()->whereKey($thread->id)->lockForUpdate()->first();

            $prior = ReviewAddressItem::query()->where('thread_id', $thread->id)->where('item_key', $key)->latest('id')->first();
            $open = collect($this->openItems($thread))->firstWhere('key', $key);

            if ($open === null || $open['pr']['url'] !== $prUrl || $prior?->status === 'wont_fix') {
                throw self::refused('This item is not open any more.');
            }

            $this->waitingRequest($thread, $key)?->delete();

            $item = ReviewAddressItem::query()->create([
                'thread_id' => $thread->id,
                'task_run_id' => null,
                'repo' => $open['pr']['repo'],
                'pr_number' => $open['pr']['number'],
                'pr_url' => $open['pr']['url'],
                'item_key' => $key,
                'kind' => $open['kind'],
                'source' => $open['source'],
                'author_login' => $open['author'],
                'severity' => $open['severity'],
                'is_question' => $open['isQuestion'],
                'file_path' => $open['file'],
                'line_number' => $open['line'],
                'summary' => Str::limit($open['summary'], 290),
                'status' => 'wont_fix',
                'why' => "Dismissed by {$person->name}.",
                'requested_by_user_id' => $person->id,
            ]);
            ThreadPageRevision::bump($thread->id);

            return $item;
        });
    }

    /**
     * The press on an item that no fix turn has taken up yet.
     */
    private function waitingRequest(Thread $thread, string $key): ?ReviewAddressItem
    {
        return ReviewAddressItem::query()->where('thread_id', $thread->id)->where('item_key', $key)->whereNull('task_run_id')->whereNotNull('request')->where('status', 'queued')->first();
    }

    private static function refused(string $sentence): ThreadActionRefused
    {
        return new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, $sentence, [], 422);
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
                'commentAuthors' => [],
                'proof' => $finding->proof_status,
            ];
        }

        $settled = ReviewAddressItem::query()->where('pr_url', $pr['url'])->where('source', 'teammate')->whereIn('status', self::SETTLED)->get()->groupBy('item_key');
        $repoFullName = Repository::githubNameFor($pr['repo']);
        $mayStartById = [];
        $mayStart = function (?int $githubId, string $login, ?string $type, ?bool $storedVerdict) use ($repoFullName, $mayLookUp, &$mayStartById): bool {
            return $mayStartById[(int) $githubId] ??= $this->mayStart($repoFullName, $githubId, $login, $type, $storedVerdict, $mayLookUp);
        };

        foreach (PrTeammateReviewThread::query()->where('pr_url', $pr['url'])->where('is_resolved', false)->orderBy('id')->get() as $teammateThread) {
            $key = "thread:{$teammateThread->id}";
            // From when the item entered a plan: a comment after that is one Yak has not seen, whenever it settled.
            $lastSettled = $settled->get($key)?->max('created_at');

            if (! $mayStart($teammateThread->author_github_id, $teammateThread->author_login, $teammateThread->comments[0]['authorType'] ?? null, $teammateThread->author_permitted)) {
                continue;
            }

            // Only what people who may start Yak wrote reaches the agent; other replies in the thread are left out.
            $comments = array_values(array_filter($teammateThread->comments, fn (array $comment): bool => $mayStart($comment['authorId'] ?? null, $comment['author'], $comment['authorType'] ?? null, $comment['authorPermitted'] ?? null)));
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
                'commentAuthors' => array_values(array_unique(array_column($comments, 'author'))),
                'proof' => null,
            ];
        }

        // A comment review leaves a teammate's standing state as it was, as on GitHub.
        $latestByAuthor = PrTeammateReview::query()->where('pr_url', $pr['url'])->where('state', '!=', 'commented')->orderBy('id')->get()->keyBy(fn (PrTeammateReview $review): string => strtolower($review->author_login));

        foreach ($latestByAuthor as $review) {
            $key = "review:{$review->id}";

            if ($review->state !== 'changes_requested' || trim((string) $review->body) === '' || $settled->has($key) || ! $mayStart($review->author_github_id, $review->author_login, null, $review->author_permitted)) {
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
                'commentAuthors' => [$review->author_login],
                'proof' => null,
            ];
        }

        return $items;
    }

    /**
     * An optional remark of a review. A question carries the same severity and is no nit.
     *
     * @param  ReviewItem  $item
     */
    public static function isNit(array $item): bool
    {
        return $item['severity'] === 'consider' && ! $item['isQuestion'];
    }

    private static function firstLine(string $body): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/```.*?```/s', ' ', str_replace(['**', '__'], '', $body))));

        return Str::limit(preg_match('/^(.+?[.!?])(?:\s|$)/u', $text, $first) === 1 ? $first[1] : $text, 200);
    }
}
