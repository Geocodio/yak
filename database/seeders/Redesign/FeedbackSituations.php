<?php

namespace Database\Seeders\Redesign;

use App\Enums\FeedbackIntent;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrTeammateComment;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What the Feedback tab can look like, one situation per pull request. The demo data and the saved pages of the page tests
 * are both made here, so a preview shows what the tests check.
 */
final class FeedbackSituations
{
    /** Each situation with the title of its thread in the demo data. */
    public const array TITLES = [
        'nobody' => 'Show the plan name in the usage mail',
        'asked' => 'Sort the invoice list by date',
        'question' => 'Export the audit log as CSV',
        'working' => 'Limit the size of an upload',
        'answered' => 'Keep the filters when a person goes back',
        'approved' => 'Show who invited a team member',
        'clash' => 'Send a mail when an export is ready',
        'talk' => 'Add a search to the member list',
        'outside' => 'Accept phone numbers with spaces',
        'unclear' => 'Move the export button into the menu',
        'yak' => 'Cache the exchange rates',
        'refused' => 'Hide archived teams in the switcher',
        'loading' => 'Round the totals on the invoice',
        'failed' => 'Rename the billing page',
        'merged' => 'Log in with a passkey',
        'many' => 'Rebuild the settings page',
    ];

    private const string PRIYA = 'priya-shah';

    private const string SAM = 'sam-lee';

    private const string OUTSIDER = 'casey-dev';

    private const string FIX = 'b72d4f1000000000000000000000000000000000';

    private const string FILE = 'app/Exports/AuditLogCsv.php';

    private int $minutes = 0;

    public function __construct(private readonly ThreadRepository $row) {}

    public function build(string $situation): void
    {
        $this->row->forceFill(['feedback_synced_at' => now(), 'ci_status' => 'passing'])->save();
        $this->yakReview(isFixed: $situation !== 'yak');

        match ($situation) {
            'nobody', 'yak' => null,
            'asked' => $this->ask([self::PRIYA], 120),
            'question' => $this->question(),
            'working' => $this->working(),
            'answered' => $this->answered(),
            'approved' => $this->approved(),
            'clash' => $this->clash(),
            'talk' => $this->talk(),
            'outside' => $this->comment(self::OUTSIDER, 'The number of my office has a slash in it. Can you accept that too?', FeedbackIntent::Unclear, isPermitted: false),
            'unclear' => $this->comment(self::SAM, 'Hmm, the menu is quite long already.', FeedbackIntent::Unclear),
            'refused' => $this->refused(),
            'loading' => $this->row->forceFill(['feedback_synced_at' => null])->save(),
            'failed' => $this->failed(),
            'merged' => $this->merged(),
            'many' => $this->many(),
            default => throw new InvalidArgumentException("There is no situation {$situation}."),
        };
    }

    /** @param list<string> $logins */
    private function ask(array $logins, int $minutesAgo): void
    {
        $this->row->forceFill(['pull_request_requested_reviewers' => $logins, 'pull_request_review_requested_at' => now()->subMinutes($minutesAgo)])->save();
    }

    /** One comment fixed, one question with an answer to read, and one still to do. */
    private function question(): void
    {
        $review = $this->review(self::PRIYA, 'changes_requested', 'Good start. One thing I do not understand, and two small ones.');
        $this->plan($this->line($review, 12, 'Use the shared header list here.'), ['status' => 'fixed', 'sha' => self::FIX, 'reply_body' => 'Fixed in b72d4f1.', 'reply_status' => 'posted', 'why' => 'It uses the shared header list.']);
        $this->plan($this->line($review, 26, 'Why does the export leave out archived teams?', FeedbackIntent::Question), ['status' => 'handled', 'is_question' => true, 'why' => 'The usage page leaves them out as well.', 'reply_body' => 'The usage page leaves them out as well, so the totals of the file match what a person sees there.', 'reply_status' => 'ready']);
        $this->line($review, 44, 'Add the time zone to the dates.');
    }

    private function working(): void
    {
        $run = TaskRun::factory()->create(['thread_id' => $this->row->thread_id, 'turn_state' => 'running', 'started_at' => now()->subMinutes(2)]);
        $review = $this->review(self::PRIYA, 'changes_requested', null);
        $this->plan($this->line($review, 12, 'Check the size before the file is read.'), ['status' => 'fixing', 'task_run_id' => $run->id]);
        $this->plan($this->line($review, 26, 'Where does the limit of 25 MB come from?', FeedbackIntent::Question), ['status' => 'queued', 'is_question' => true, 'task_run_id' => $run->id]);
        $this->line($review, 44, 'Say the limit in the error message.');
        $this->line($review, 51, 'Nice test!', FeedbackIntent::Note);
    }

    private function answered(): void
    {
        $review = $this->review(self::PRIYA, 'changes_requested', null);

        foreach ([12 => 'Read the filters from the address.', 26 => 'Forget them when a person logs out.'] as $line => $body) {
            $this->plan($this->line($review, $line, $body), ['status' => 'fixed', 'sha' => self::FIX, 'reply_body' => 'Fixed in b72d4f1.', 'reply_status' => 'posted']);
        }

        $this->plan($this->line($review, 44, 'Does this work with two tabs?', FeedbackIntent::Question), ['status' => 'handled', 'is_question' => true, 'reply_body' => 'Yes, each tab keeps its own filters.', 'reply_status' => 'posted']);
    }

    private function approved(): void
    {
        $this->review(self::PRIYA, 'approved', "Works for me, I tried it on the preview.\n\nWe could show the date of the invite as well, but not in this change.", FeedbackIntent::Note);
    }

    private function clash(): void
    {
        $first = $this->line($this->review(self::PRIYA, 'changes_requested', null), 26, 'Send this in the background. A big export holds the page for a minute.');
        $second = $this->line($this->review(self::SAM, 'commented', null), 26, 'Please keep this synchronous. People wait for the file.');

        foreach ([$first, $second] as $thread) {
            $thread->update(['clash' => "clash-{$first->id}"]);
        }
    }

    /** A comment on the pull request itself, answered by the person, and a new question. */
    private function talk(): void
    {
        $this->plan($this->comment(self::SAM, 'Can people search by mail address too?', FeedbackIntent::Question), ['status' => 'handled', 'is_question' => true, 'reply_body' => 'Yes, the name and the mail address both work.', 'reply_status' => 'posted']);
        $this->plan($this->comment(self::PRIYA, 'What happens with 5,000 members?', FeedbackIntent::Question), ['status' => 'handled', 'is_question' => true, 'reply_body' => 'The search runs on the server and shows the first 50, so the page stays fast.', 'reply_status' => 'ready']);
    }

    private function refused(): void
    {
        $review = $this->review(self::PRIYA, 'commented', null);
        $this->plan($this->line($review, 12, 'Can a person still open an archived team by its link?', FeedbackIntent::Question), ['status' => 'handled', 'is_question' => true, 'reply_body' => 'Yes, only the switcher hides it.', 'reply_status' => 'failed', 'reply_error' => 'Validation failed: the conversation is locked.']);
    }

    private function failed(): void
    {
        $review = $this->review(self::PRIYA, 'changes_requested', null);
        $this->line($review, 12, 'Keep the old address working.');
        $this->row->forceFill(['feedback_synced_at' => now()->subMinutes(25), 'feedback_sync_failed_at' => now()->subMinute()])->save();
    }

    private function merged(): void
    {
        $this->approved();
        $this->row->forceFill(['pull_request_state' => 'merged', 'pull_request_closed_at' => now()])->save();
    }

    /** Forty comments of two people in every state, and somebody who came back after a first review. */
    private function many(): void
    {
        $first = $this->review(self::PRIYA, 'changes_requested', 'A first round of remarks.');

        foreach (range(1, 24) as $number) {
            $this->plan($this->line($first, 10 + $number, "Remark {$number}: use the shared field of the settings page here."), ['status' => 'fixed', 'sha' => self::FIX, 'reply_body' => 'Fixed in b72d4f1.', 'reply_status' => 'posted']);
        }

        $second = $this->review(self::PRIYA, 'changes_requested', 'Almost there.');

        foreach (range(25, 32) as $number) {
            $this->line($second, 10 + $number, "Remark {$number}: this label is not the one of the other pages, and a long sentence like this one has to break well on a phone.");
        }

        $sam = $this->review(self::SAM, 'commented', null);

        foreach (range(33, 38) as $number) {
            $this->line($sam, 10 + $number, "Remark {$number}: nice.", FeedbackIntent::Note);
        }

        $this->plan($this->line($sam, 60, 'Why is this a select and not a radio?', FeedbackIntent::Question), ['status' => 'handled', 'is_question' => true, 'reply_body' => 'It has nine options, and a radio list of nine pushes the rest of the page down.', 'reply_status' => 'ready']);
    }

    private function yakReview(bool $isFixed): void
    {
        $url = (string) $this->row->pull_request_url;
        $task = YakTask::factory()->create(['mode' => TaskMode::Review, 'status' => TaskStatus::Success, 'repo' => $this->row->repo, 'pr_url' => $url, 'started_at' => now()->subHours(4), 'completed_at' => now()->subHours(4)]);
        $review = PrReview::factory()->create([
            'yak_task_id' => $task->id, 'repo' => $this->row->repo, 'pr_number' => $this->row->pull_request_number, 'pr_url' => $url, 'commit_sha_reviewed' => $this->row->pull_request_head_sha,
            'verdict' => $isFixed ? 'Approve' : 'Request changes', 'summary' => 'Two things to fix.', 'submitted_at' => now()->subHours(4),
        ]);

        foreach ([['must_fix', 31, 'The file opens again for every row.'], ['should_fix', 57, 'A failed export keeps the state `running`.']] as [$severity, $line, $body]) {
            PrReviewFinding::factory()->create([
                'pr_review_id' => $review->id, 'repo' => $review->repo, 'pr_number' => $review->pr_number, 'pr_url' => $url, 'severity' => $severity, 'file_path' => self::FILE, 'line_number' => $line, 'body' => $body,
                'resolution_status' => $isFixed ? 'fixed' : 'untouched', 'placement' => PrReviewFinding::PLACEMENT_INLINE,
            ]);
        }

        if (! $isFixed) {
            // A person stopped Yak, so its findings wait.
            $this->row->forceFill(['review_stopped_for' => 'person'])->save();
        }
    }

    private function review(string $login, string $state, ?string $body, FeedbackIntent $intent = FeedbackIntent::Note): PrTeammateReview
    {
        return PrTeammateReview::factory()->create([...$this->pullRequest(), ...$this->author($login), 'author_permitted' => true, 'state' => $state, 'body' => $body, 'intent' => $intent, 'submitted_at' => $this->next()]);
    }

    private function line(PrTeammateReview $review, int $line, string $body, FeedbackIntent $intent = FeedbackIntent::Request): PrTeammateReviewThread
    {
        $id = 7_000_000 + PrTeammateReviewThread::query()->count();
        $at = $review->submitted_at;
        $start = $line - 3;

        return PrTeammateReviewThread::factory()->create([
            ...$this->pullRequest(), 'github_review_id' => $review->github_review_id, 'github_comment_id' => $id, 'github_thread_id' => "PRRT_{$id}", ...$this->author($review->author_login), 'author_permitted' => true, 'review_state' => $review->state, 'body' => $body, 'intent' => $intent,
            'file_path' => self::FILE, 'line_number' => $line, 'url' => "{$this->row->pull_request_url}#discussion_r{$id}", 'commented_at' => $at, 'last_commented_at' => $at,
            'diff_hunk' => "@@ -{$start},3 +{$start},4 @@\n     public function rows(): iterable\n     {\n-        return \$this->entries->all();\n+        \$entries = \$this->entries->lazy();\n+        return \$entries->map(\$this->row(...));",
            'comments' => [['id' => $id, 'author' => $review->author_login, 'authorId' => $review->author_github_id, 'authorType' => 'User', 'authorPermitted' => true, 'body' => $body, 'url' => null, 'createdAt' => $at?->toIso8601String(), 'reviewId' => $review->github_review_id]],
        ]);
    }

    private function comment(string $login, string $body, FeedbackIntent $intent, bool $isPermitted = true): PrTeammateComment
    {
        return PrTeammateComment::factory()->create([...$this->pullRequest(), ...$this->author($login), 'author_permitted' => $isPermitted, 'body' => $body, 'intent' => $intent, 'commented_at' => $this->next()]);
    }

    /** @param array<string, mixed> $attributes */
    private function plan(PrTeammateReviewThread|PrTeammateComment $said, array $attributes): void
    {
        $isLine = $said instanceof PrTeammateReviewThread;

        ReviewAddressItem::factory()->create([
            ...$this->pullRequest(), 'thread_id' => $this->row->thread_id, 'item_key' => ($isLine ? 'thread:' : 'comment:') . $said->id,
            'kind' => $isLine ? ReviewAddressItem::KIND_TEAMMATE_THREAD : ReviewAddressItem::KIND_TEAMMATE_COMMENT, 'source' => 'teammate', 'author_login' => $said->author_login, 'severity' => null,
            'file_path' => $isLine ? $said->file_path : null, 'line_number' => $isLine ? $said->line_number : null, 'summary' => $said->body, ...$attributes,
        ]);
    }

    /**
     * Somebody who uses Yak may start it; somebody without an account here is from outside.
     *
     * @return array{author_login: string, author_github_id: int}
     */
    private function author(string $login): array
    {
        return ['author_login' => $login, 'author_github_id' => (int) (User::query()->where('github_login', $login)->value('github_id') ?? 99)];
    }

    /** @return array{repo: string, pr_number: int, pr_url: string} */
    private function pullRequest(): array
    {
        return ['repo' => $this->row->repo, 'pr_number' => (int) $this->row->pull_request_number, 'pr_url' => (string) $this->row->pull_request_url];
    }

    /** Each thing somebody says comes a while after the one before. */
    private function next(): CarbonImmutable
    {
        $this->minutes += 25;

        return now()->subHours(3)->addMinutes(min($this->minutes, 170));
    }
}
