<?php

namespace App\Services\Threads\Reviews;

use App\Enums\FeedbackIntent;
use App\Jobs\Threads\PostReviewReplyJob;
use App\Models\ActionRun;
use App\Models\ReviewAddressItem;
use App\Models\Thread;

/**
 * The one state a person reads of something somebody said on a pull request. The pages, the thread list and the
 * notifications all take it from here.
 *
 * For a person to act on, the most urgent first: `not_posted` (GitHub did not take the reply), `choose` (two people want
 * different things), `answer` (a reply waits to be read and sent), `unclear` (Yak does not know what is asked), `decide` (a
 * question of Yak's own about it), `outside` (somebody who may not start Yak wrote it). For Yak: `reading`, `next`,
 * `fixing`, `writing` (an answer), `posting`. Done: `fixed`, `answered`, `left`, `note`, `resolved`. Neither: `open` (nobody
 * works on it) and `held` (the fix did not work).
 *
 * @phpstan-import-type FeedbackSubject from TeammateFeedback
 */
final class FeedbackState
{
    /** @var list<string> */
    public const FOR_PERSON = ['not_posted', 'choose', 'answer', 'unclear', 'decide', 'outside'];

    /** @var list<string> */
    public const FOR_YAK = ['reading', 'next', 'fixing', 'writing', 'posting'];

    /** @var list<string> */
    public const DONE = ['fixed', 'answered', 'left', 'note', 'resolved'];

    /**
     * @param  FeedbackSubject  $subject
     * @param  bool  $isYakOn  whether Yak goes on with this pull request by itself
     * @param  int|null  $activeRunId  the turn that runs in the thread
     * @param  list<string>  $askedKeys  items that a question of Yak's is open about
     */
    public static function of(array $subject, bool $isYakOn, ?int $activeRunId, array $askedKeys): string
    {
        $last = $subject['last'];
        $isQuestion = $subject['intent'] === FeedbackIntent::Question;

        return match (true) {
            $last?->reply_status === 'posting' => self::isSending($last) ? 'posting' : 'not_posted',
            $last?->reply_status === 'failed' => 'not_posted',
            $subject['isResolved'] => 'resolved',
            $subject['clash'] !== null => 'choose',
            // Yak's own line under a fix needs nobody, but the words of a person wait there until they went out.
            $last?->reply_status === 'ready' && $subject['isSettled'] && ($last->status !== 'fixed' || $last->reply_decided_by_user_id !== null) => 'answer',
            $subject['isSettled'] => match (true) {
                $last?->status === 'fixed' => 'fixed',
                $last?->reply_status === 'posted' => 'answered',
                default => 'left',
            },
            ! $subject['isPermitted'] && ! $subject['isPressed'] => 'outside',
            in_array($subject['key'], $askedKeys, true) => 'decide',
            ! $subject['isPressed'] && $last?->status === 'held' => 'held',
            ! $subject['isPressed'] && ($last?->taken_off_by_user_id !== null || $last?->status === 'skipped') => 'left',
            $subject['intent'] === null => 'reading',
            $subject['intent'] === FeedbackIntent::Unclear => 'unclear',
            $subject['intent'] === FeedbackIntent::Note => 'note',
            $last?->status === 'fixing' && $last->task_run_id === $activeRunId && $activeRunId !== null => $isQuestion ? 'writing' : 'fixing',
            ! $isYakOn => 'open',
            default => $isQuestion ? 'writing' : 'next',
        };
    }

    /**
     * The position of a state among those a person acts on, the most urgent first; null for any other.
     */
    public static function urgency(string $state): ?int
    {
        $position = array_search($state, self::FOR_PERSON, true);

        return $position === false ? null : $position;
    }

    /**
     * Whether the text that waits is a no to a request, or words of a person, and not Yak's answer to a question.
     *
     * @param  FeedbackSubject  $subject
     */
    public static function isReply(array $subject): bool
    {
        $last = $subject['last'];

        return $last !== null && ($last->status === 'wont_fix' || $last->reply_decided_by_user_id !== null);
    }

    /** A reply whose job died is not on its way any more. */
    private static function isSending(ReviewAddressItem $item): bool
    {
        $run = ActionRun::query()->where('subject_type', (new Thread)->getMorphClass())->where('subject_id', $item->thread_id)->where('kind', PostReviewReplyJob::kind($item->id))->latest('id')->first();

        // The run is stored a moment after the text.
        return $run === null ? $item->updated_at?->greaterThan(now()->subMinute()) === true : $run->status === 'pending' && ! $run->isStale();
    }
}
