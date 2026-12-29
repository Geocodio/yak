<?php

namespace App\Services\Threads\Reviews;

use App\Http\Resources\ReviewStatusData;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Push\PushEvent;
use App\Services\Push\PushRecipients;
use App\Services\Push\ThreadPush;
use Illuminate\Support\Facades\Cache;

/**
 * Tells the people of a thread what the review loop of one pull request needs from them: a question, a stop it cannot
 * get past (too many rounds, a finding that two fixes did not solve, a failed turn or no push, the usage limit), and, once per loop,
 * that the review is done. Each kind goes out once per loop: `review_notified_for` holds the kinds sent, and a person
 * acting clears it. A stop by a person sends nothing.
 */
class ReviewLoopNotices
{
    public function __construct(
        private readonly ThreadPush $push,
        private readonly PushRecipients $recipients,
    ) {}

    /**
     * Sends what the row's status calls for and has not been sent in this loop. Reads stored data and queues pushes only.
     */
    public function send(ThreadRepository $row): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);

        if ($thread === null || ! $thread->isOpen() || $row->pull_request_url === null) {
            return;
        }

        $status = ReviewStatusData::for($row);
        $kind = match (true) {
            $status['counts']['questions'] > 0 => 'question',
            in_array($status['key'], ['paused', 'failed'], true), $status['key'] === 'needs_you' && $row->review_stopped_for !== null => 'stuck',
            in_array($status['key'], ['reviewed', 'ready'], true) && $row->review_rounds !== null => 'reviewed',
            default => null,
        };

        if ($kind === null) {
            return;
        }

        Cache::lock("review-notice:{$row->id}", 10)->get(function () use ($row, $thread, $kind): void {
            $row->refresh();
            $sent = array_filter(explode(',', (string) $row->review_notified_for));

            if (in_array($kind, $sent, true)) {
                return;
            }

            $row->forceFill(['review_notified_for' => implode(',', [...$sent, $kind])])->save();
            $number = '#' . $row->pull_request_number;
            $body = match ($kind) {
                'question' => "Yak has a question about the review of {$number}.",
                'stuck' => "Yak cannot go on with the review of {$number} by itself.",
                default => "Yak finished the review of {$number}.",
            };

            $this->push->send($kind === 'reviewed' ? PushEvent::PullRequest : PushEvent::NeedsYou, $thread, $this->recipients->forBlockedThread($thread), $body, "review-loop-{$row->id}-{$kind}");
        });
    }
}
