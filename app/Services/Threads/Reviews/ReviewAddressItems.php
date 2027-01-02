<?php

namespace App\Services\Threads\Reviews;

use App\Enums\FeedbackIntent;
use App\Exceptions\ThreadActionRefused;
use App\Models\PrReviewFinding;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadTurns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The open review feedback of the pull requests a thread holds, and the plan an address turn makes of it: Yak's open
 * findings (every placement, also the ones the cap cut), and what people who may start Yak asked for in review threads,
 * in the text of their reviews and in comments on the pull request.
 *
 * @phpstan-import-type ReviewRow from ThreadReviews
 * @phpstan-import-type FeedbackSubject from TeammateFeedback
 *
 * @phpstan-type ReviewItem array{key: string, kind: string, source: string, pr: array{number: int, repo: string, url: string}, holderThreadId: int, severity: ?string, isQuestion: bool, isSuggestion: bool, file: ?string, line: ?int, summary: string, body: string, author: ?string, commentAuthors: list<string>, proof: ?string}
 */
class ReviewAddressItems
{
    public function __construct(private readonly ThreadReviews $reviews, private readonly TeammateFeedback $feedback) {}

    /**
     * The pull requests the thread may address: the ones it (or, for a main thread, a sub-thread) holds as primary.
     *
     * @return list<ReviewRow>
     */
    public function pullRequests(Thread $thread, ?int $number = null): array
    {
        return array_values(array_filter(
            $this->reviews->forThread($thread, $number),
            fn (array $row): bool => $row['isPrimary'],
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
        return array_merge(...array_values($this->forPullRequests($this->pullRequests($thread, $number), $mayLookUp)));
    }

    /**
     * {@see openItems()} of pull requests whose rows the caller has already, read with the same few queries as one.
     *
     * @param  list<ReviewRow>  $rows
     * @return array<string, list<ReviewItem>> by pull request URL; none for one that another thread owns
     */
    public function openItemsOfEach(array $rows): array
    {
        $own = array_values(array_filter($rows, fn (array $row): bool => $row['isPrimary']));

        return [...array_fill_keys(array_map(fn (array $row): string => $row['pullRequest']['url'], $rows), []), ...$this->forPullRequests($own, false)];
    }

    /**
     * What teammates left open on the given pull requests, also on one that another thread owns: for a page to show.
     *
     * @param  list<ReviewRow>  $rows
     * @return list<ReviewItem>
     */
    public function openTeammateItems(array $rows): array
    {
        $items = array_merge(...array_values($this->forPullRequests($rows, false)));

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
     * Records what Yak did with an item. A question of a person ends in an answer and never in a change.
     *
     * @throws ThreadActionRefused
     */
    public function mark(Thread $thread, string $key, string $status, ?string $sha, ?string $why, bool $asSuggested, mixed $choice = null, ?string $reply = null): ReviewAddressItem
    {
        if (! in_array($status, ReviewAddressItem::MARKS, true)) {
            throw new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, 'status is one of ' . implode(', ', ReviewAddressItem::MARKS) . '.', [], 422);
        }

        $item = $this->find($thread, $key);

        if ($item->taken_off_by_user_id !== null) {
            $name = User::query()->whereKey($item->taken_off_by_user_id)->value('name') ?? 'A person';

            throw new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, "{$name} took {$key} off the plan. Leave it as it is.", [], 422);
        }

        if ($item->isFromTeammate() && $item->is_question && in_array($status, ['fixed', 'handled', 'wont_fix'], true) && ($status === 'fixed' || (blank($reply) && blank($item->reply_body)))) {
            throw self::refused("{$key} is a question, so change no code for it. Mark it handled with the answer in `reply`; a person reads the answer before it is sent.");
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

        // Decided in the same write, so a text that a person wrote or just sent is never swapped for another one.
        if (ReviewAddressItem::query()->whereKey($item->id)->whereNull('reply_decided_by_user_id')->where(fn (Builder $query) => $query->whereNull('reply_status')->orWhereNotIn('reply_status', ['posting', 'posted']))->update(['reply_body' => Str::limit($body, 4000), 'reply_status' => 'ready', 'reply_error' => null]) === 0) {
            throw new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, "A person took over the reply on {$key}. Leave it as it is.", [], 422);
        }

        $item->refresh();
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
     * carries a choice and one of its other options. Pressing the same thing again keeps the one row. What somebody from
     * outside wrote reaches Yak only as the text the person saw when they pressed.
     *
     * @param  string|null  $seenHash  {@see TeammateFeedback::textHash()} of the text on the person's screen
     *
     * @throws ThreadActionRefused
     */
    public function request(Thread $thread, User $person, string $prUrl, string $key, string $request, ?string $seenHash = null): ReviewAddressItem
    {
        return DB::transaction(function () use ($thread, $person, $prUrl, $key, $request, $seenHash): ReviewAddressItem {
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
                $open = $this->waitingItem($thread, $prUrl, $key);

                // A person may overrule Yak on an item it decided to leave.
                $isLeft = $prior !== null && in_array($prior->status, ['wont_fix', 'handled', 'skipped', 'held'], true);

                if (! $isLeft && $open === null) {
                    throw self::refused('This item is not open any more.');
                }

                if ($prior !== null && $prior->task_run_id !== null && in_array($prior->status, ['queued', 'fixing'], true) && ThreadTurns::activeTurn($thread)?->id === $prior->task_run_id) {
                    throw self::refused('Yak is already working on this item.');
                }

                $attributes = $open === null ? [] : ['repo' => $open['pr']['repo'], 'pr_number' => $open['pr']['number'], 'pr_url' => $open['pr']['url'], 'kind' => $open['kind'], 'source' => $open['source'], 'author_login' => $open['author'], 'severity' => $open['severity'], 'is_question' => $open['isQuestion'], 'file_path' => $open['file'], 'line_number' => $open['line'], 'summary' => Str::limit($open['summary'], 290)];

                if (! str_starts_with($key, 'finding:')) {
                    // The person wants the code changed, also when the comment only asked something.
                    $attributes = [...$attributes, 'is_question' => false, 'released_text' => $this->released($prUrl, (string) ($open['pr']['repo'] ?? $prior?->repo), $key, $seenHash, $prior?->released_text)];
                }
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
            $open = $this->waitingItem($thread, $prUrl, $key);
            // An answer that Yak wrote and nobody sent can still be dropped.
            $draft = $prior?->pr_url === $prUrl && $prior->isFromTeammate() && in_array($prior->reply_status, ['ready', 'failed'], true) ? $prior : null;

            if (($open === null && $draft === null) || ($prior?->status === 'wont_fix' && $draft === null)) {
                throw self::refused('This item is not open any more.');
            }

            $this->waitingRequest($thread, $key)?->delete();
            $draft?->update(['reply_status' => 'withdrawn']);
            $subject = $this->feedback->find($prUrl, (string) ($open['pr']['repo'] ?? $prior?->repo), $key);
            $seenAt = ($subject === null ? null : TeammateFeedback::lastSaidAt($subject)) ?? now();

            // The fix stands; only the reply under it goes.
            if ($open === null && $draft->status === 'fixed') {
                ThreadPageRevision::bump($thread->id);

                return $draft;
            }

            if ($open === null) {
                $item = $draft->replicate(['task_run_id', 'request', 'reply_body', 'reply_status', 'reply_github_id', 'reply_error', 'reply_decided_by_user_id', 'released_text']);
                $item->fill(['status' => 'wont_fix', 'why' => "Dismissed by {$person->name}.", 'requested_by_user_id' => $person->id, 'created_at' => $seenAt])->save();
                ThreadPageRevision::bump($thread->id);

                return $item;
            }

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
                'created_at' => $seenAt,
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

    /**
     * An item a person may act on: every open one, also what waits for their decision.
     *
     * @return ReviewItem|null
     *
     * @throws ThreadActionRefused
     */
    private function waitingItem(Thread $thread, string $prUrl, string $key): ?array
    {
        $row = collect($this->pullRequests($thread))->first(fn (array $row): bool => $row['pullRequest']['url'] === $prUrl);
        $item = $row === null ? null : collect($this->forPullRequests([$row], false, onlyForYak: false)[$prUrl])->firstWhere('key', $key);

        if ($item !== null && $item['source'] === 'teammate' && ($this->feedback->find($prUrl, $item['pr']['repo'], $key)['clash'] ?? null) !== null) {
            throw self::refused('Two people want different things here. Choose one of them first.');
        }

        return $item;
    }

    /**
     * The text of somebody from outside that the press lets Yak read, or null for a person whose words Yak reads anyway.
     * The review bar shows no text, so a press there only repeats what a person released before.
     *
     * @param  string|null  $before  what an earlier press released
     *
     * @throws ThreadActionRefused
     */
    private function released(string $prUrl, string $repo, string $key, ?string $seenHash, ?string $before): ?string
    {
        $subject = $this->feedback->find($prUrl, $repo, $key);

        if ($subject === null || $subject['isPermitted']) {
            return null;
        }

        $text = TeammateFeedback::shownText($subject['body']);
        $isSeen = $seenHash === null ? $before === $text : hash_equals(TeammateFeedback::textHash($subject['body']), $seenHash);

        if (! $isSeen) {
            throw self::refused('The comment changed. Read it again before Yak works on it.');
        }

        return $text === '' ? throw self::refused('There is no text to read in this comment.') : $text;
    }

    private static function refused(string $sentence): ThreadActionRefused
    {
        return new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, $sentence, [], 422);
    }

    /**
     * @param  list<ReviewRow>  $rows
     * @param  bool  $onlyForYak  false for everything people still wait for, also what a person must decide first
     * @return array<string, list<ReviewItem>> by pull request URL
     */
    private function forPullRequests(array $rows, bool $mayLookUp, bool $onlyForYak = true): array
    {
        if ($rows === []) {
            return [];
        }

        $repos = array_column(array_column($rows, 'pullRequest'), 'repo', 'url');
        $findings = $this->reviews->findingsThatCountOfEach(array_keys($repos));
        $subjects = $this->feedback->subjectsOfEach($repos, $mayLookUp);
        $items = [];

        foreach ($rows as $row) {
            $url = $row['pullRequest']['url'];
            $items[$url] = self::itemsOf($row, $findings[$url], $subjects[$url], $onlyForYak);
        }

        return $items;
    }

    /**
     * @param  ReviewRow  $row
     * @param  Collection<int, PrReviewFinding>  $findings  the ones that count, settled ones too
     * @param  list<FeedbackSubject>  $subjects
     * @return list<ReviewItem>
     */
    private static function itemsOf(array $row, Collection $findings, array $subjects, bool $onlyForYak): array
    {
        $pr = ['number' => $row['pullRequest']['number'], 'repo' => $row['pullRequest']['repo'], 'url' => $row['pullRequest']['url']];
        $items = [];

        foreach ($findings->filter(fn (PrReviewFinding $finding): bool => $finding->isOpen()) as $finding) {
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

        foreach ($subjects as $subject) {
            $isForYak = TeammateFeedback::isForYak($subject);

            if ($subject['isResolved'] || $subject['isSettled'] || ($onlyForYak && ! $isForYak)) {
                continue;
            }

            $items[] = [
                'key' => $subject['key'],
                'kind' => $subject['kind'],
                'source' => 'teammate',
                'pr' => $pr,
                'holderThreadId' => $row['threadId'],
                'severity' => null,
                'isQuestion' => $subject['intent'] === FeedbackIntent::Question,
                'isSuggestion' => false,
                'file' => $subject['file'],
                'line' => $subject['line'],
                'summary' => TeammateFeedback::summary($subject),
                'body' => TeammateFeedback::textForYak($subject),
                'author' => $subject['author'],
                'commentAuthors' => array_values(array_unique([$subject['author'], ...array_column(TeammateFeedback::permittedComments($subject), 'author')])),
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

    /** The first sentence of a comment, without its code. */
    public static function firstLine(string $body): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/```.*?```/s', ' ', str_replace(['**', '__'], '', $body))));

        return Str::limit(preg_match('/^(.+?[.!?])(?:\s|$)/u', $text, $first) === 1 ? $first[1] : $text, 200);
    }
}
