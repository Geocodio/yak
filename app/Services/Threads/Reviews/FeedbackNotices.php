<?php

namespace App\Services\Threads\Reviews;

use App\Enums\FeedbackIntent;
use App\Http\Resources\ReviewStatusData;
use App\Models\PrTeammateReview;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Push\PushEvent;
use App\Services\Push\PushRecipients;
use App\Services\Push\ThreadPush;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Tells the people of a thread that somebody reviewed their pull request, asked something or approved it: one message for
 * a review, however many comments it has, and one for a comment on the pull request itself. A second message says that
 * the answers Yak wrote wait to be read.
 *
 * @phpstan-import-type FeedbackSubject from TeammateFeedback
 */
class FeedbackNotices
{
    /** What is older than this on GitHub is history that Yak reads for the first time. */
    private const NEWS_HOURS = 6;

    public function __construct(
        private readonly ThreadPush $push,
        private readonly PushRecipients $recipients,
        private readonly ReviewLoop $loop,
        private readonly TeammateFeedback $feedback,
    ) {}

    /**
     * @param  CarbonInterface  $since  when the sync that may have stored something new began
     */
    public function send(string $prUrl, string $repo, CarbonInterface $since): void
    {
        $row = $this->loop->rowOf($prUrl);
        $thread = $row?->thread;

        if ($row === null || $thread === null || ! $thread->isOpen()) {
            return;
        }

        $subjects = collect($this->feedback->subjects($prUrl, $repo));
        $stored = $since->copy()->startOfSecond();
        $reviews = PrTeammateReview::query()->where('pr_url', $prUrl)->where('created_at', '>=', $stored)->where('submitted_at', '>=', now()->subHours(self::NEWS_HOURS))->where('state', '!=', 'dismissed')->get();

        foreach ($reviews as $review) {
            $said = $subjects->filter(fn (array $subject): bool => $subject['reviewId'] === $review->github_review_id
                || array_any($subject['comments'], fn (array $comment): bool => $comment['reviewId'] === $review->github_review_id && ! $comment['isOwnReply']));

            // GitHub makes a review of every answer, also of the ones that went out from here.
            if (! $said->contains(self::isUnread(...)) && ($said->isNotEmpty() || $review->state !== 'commented')) {
                $this->tell($row, $thread, "review-{$review->id}", $review->author_login, $review->state, array_values($said->all()));
            }
        }

        foreach ($subjects->where('kind', ReviewAddressItem::KIND_TEAMMATE_COMMENT) as $subject) {
            if (! self::isUnread($subject) && $subject['row']->created_at?->greaterThanOrEqualTo($stored) === true && $subject['at']?->greaterThan(now()->subHours(self::NEWS_HOURS)) === true) {
                $this->tell($row, $thread, "comment-{$subject['row']->id}", $subject['author'], 'commented', [$subject]);
            }
        }
    }

    /**
     * Whether another sync stored it while this one was read. The reading of that sync tells about it, once it is known what
     * it asks.
     *
     * @param  FeedbackSubject  $subject
     */
    private static function isUnread(array $subject): bool
    {
        return $subject['isPermitted'] && ! $subject['isResolved'] && $subject['intent'] === null;
    }

    /**
     * The answers that a fix turn wrote wait for a person: one message for all of them.
     */
    public function answersReady(TaskRun $run, ThreadRepository $row): void
    {
        $authors = ReviewAddressItem::query()->where('task_run_id', $run->id)->where('pr_url', $row->pull_request_url)->where('source', 'teammate')
            ->where('status', '!=', 'fixed')->where('reply_status', 'ready')->get()->map(fn (ReviewAddressItem $item): string => (string) $item->author_login)->filter()->unique()->values();
        $thread = $authors->isEmpty() ? null : Thread::query()->withoutGlobalScopes()->find($row->thread_id);

        if ($thread === null || ! $thread->isOpen() || ! Cache::add("feedback-answers:{$run->id}:{$row->id}", true, now()->addDay())) {
            return;
        }

        $names = implode(' and ', array_values(ReviewStatusData::names(array_values($authors->take(2)->all())))) . ($authors->count() > 2 ? ' and others' : '');
        $this->push->send(PushEvent::NeedsYou, $thread, $this->recipients->forBlockedThread($thread), "Yak wrote an answer to {$names} on #{$row->pull_request_number}. Read it, then send it.", "feedback-answers-{$run->id}-{$row->id}");
    }

    /**
     * @param  list<FeedbackSubject>  $said
     */
    private function tell(ThreadRepository $row, Thread $thread, string $key, string $login, string $verdict, array $said): void
    {
        if (! Cache::add("feedback-notice:{$key}", true, now()->addDay())) {
            return;
        }

        $name = ReviewStatusData::names([$login])[$login];
        $number = "#{$row->pull_request_number}";
        $isAsking = array_any($said, fn (array $subject): bool => in_array($subject['intent'], [FeedbackIntent::Question, FeedbackIntent::Unclear], true));
        $needsPerson = array_any($said, fn (array $subject): bool => in_array(FeedbackState::of($subject, true, null, []), FeedbackState::FOR_PERSON, true));
        $body = match (true) {
            array_any($said, fn (array $subject): bool => $subject['clash'] !== null) => "{$name} wants something different from another person on {$number}. You choose.",
            $verdict === 'approved' => "{$name} approved {$number}" . ($isAsking ? ' and asks you something.' : '.'),
            $verdict === 'changes_requested' => "{$name} asked for changes on {$number}.",
            $isAsking => "{$name} asks you something on {$number}.",
            default => "{$name} commented on {$number}.",
        };
        $people = array_filter($this->recipients->forBlockedThread($thread), fn (User $person): bool => strcasecmp((string) $person->github_login, $login) !== 0);

        $this->push->send($needsPerson ? PushEvent::NeedsYou : PushEvent::PullRequest, $thread, $people, $body, "feedback-{$key}");
    }
}
