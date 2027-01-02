<?php

namespace App\Services\Threads\PullRequests;

use App\Channels\Slack\UserLookup;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\User;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Threads\ThreadNotificationGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Tells the person who armed a merge what happened to it: a push, and a Slack direct message (an email when they have
 * no Slack direct messages, or when Slack does not take the message). The email of a thread that read a sensitive
 * connection names nothing from it. A failed delivery never stops the merge flow.
 */
class ArmedMergeNotice
{
    public function __construct(
        private readonly ThreadPush $push,
        private readonly ThreadNotificationGuard $guard,
        private readonly UserLookup $slack,
    ) {}

    public function send(ArmedMerge $armed): void
    {
        $person = $armed->user;
        $thread = $armed->thread;

        if ($person === null || $thread === null || ! $this->guard->mayNotify($person, $thread)) {
            return;
        }

        $text = self::text($armed);
        $link = route('threads.show', $thread);

        rescue(fn () => $this->push->send($armed->state === 'merged' ? PushEvent::Merged : PushEvent::NeedsYou, $thread, [$person], $text, "armed-merge-{$armed->id}"), report: true);

        if ($armed->state === 'merged') {
            return;
        }

        if ($this->sendSlack($armed, $person, "{$text} {$link}")) {
            return;
        }

        try {
            $emailText = $this->guard->hidesContent($thread) ? ($armed->reason === 'ready' ? 'A pull request you asked Yak to merge is ready.' : 'A merge you asked Yak for needs you.') : $text;

            Mail::raw("{$emailText} {$link}", fn ($mail) => $mail->to($person->email)->subject($armed->reason === 'ready' ? 'Ready to merge' : 'Yak did not merge yet'));
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Armed merge notice failed', ['armed_merge_id' => $armed->id, 'error' => $exception->getMessage()]);
        }
    }

    /** Whether Slack took the message. Slack refuses one with status 200 and `ok: false`. */
    private function sendSlack(ArmedMerge $armed, User $person, string $text): bool
    {
        try {
            $token = (string) config('yak.channels.slack.bot_token');
            $slackUserId = $person->direct_messages_enabled && $token !== '' ? $this->slack->slackUserIdFor($person) : null;

            if ($slackUserId === null) {
                return false;
            }

            $response = Http::withToken($token)->post('https://slack.com/api/chat.postMessage', ['channel' => $slackUserId, 'text' => $text]);

            if ($response->json('ok') === true) {
                return true;
            }

            $error = $response->json('error');
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }

        Log::channel('yak')->warning('Armed merge notice Slack message was not delivered', ['armed_merge_id' => $armed->id, 'error' => $error]);

        return false;
    }

    /** One line about the state of an armed merge, for a push, a message or a tool answer. */
    public static function text(ArmedMerge $armed): string
    {
        $row = $armed->pullRequest();
        $pullRequest = ($row !== null && $armed->isOutside() ? Repository::githubNameFor($row->repo) : '') . '#' . ($row->pull_request_number ?? '?');
        $detail = $armed->detail ?? [];

        return match ($armed->state) {
            'merged' => "Merged {$pullRequest} as {$armed->user?->name}.",
            'paused' => match ($armed->reason) {
                'commit' => "Merge of {$pullRequest} paused: new commits came in after you asked.",
                'review' => "Merge of {$pullRequest} paused: " . ($detail['author'] ?? 'someone') . ' reviewed it after you asked.',
                default => "Merge of {$pullRequest} paused: " . ($detail['author'] ?? 'someone') . ' commented after you asked.',
            },
            'held' => match ($armed->reason) {
                'check_failed' => "Holding the merge of {$pullRequest}: " . implode(', ', (array) ($detail['checks'] ?? [])) . ' failed. Address it first?',
                'changes_requested' => "Holding the merge of {$pullRequest}: changes were requested. Address them first?",
                'conflicts' => "Holding the merge of {$pullRequest}: the branch conflicts with its base.",
                'behind' => "Holding the merge of {$pullRequest}: the branch is behind its base.",
                'draft' => "Holding the merge of {$pullRequest}: it is a draft.",
                'approval_needed' => "Holding the merge of {$pullRequest}: CI passed, but it needs an approval first.",
                'blocked' => "Holding the merge of {$pullRequest}: GitHub will not merge it yet (" . implode(', ', (array) ($detail['blockers'] ?? [])) . ').',
                default => "Holding the merge of {$pullRequest}.",
            },
            'failed' => "Could not merge {$pullRequest}: " . ($detail['message'] ?? 'GitHub refused the merge.'),
            'cancelled' => $armed->reason === 'ready' ? ($armed->tells_only ? "{$pullRequest} is ready to merge." : "{$pullRequest} is ready to merge: Yak pushed fixes after you asked, so it did not merge. Look at them, then merge.") : ($armed->reason === 'expired' ? "Stopped waiting to merge {$pullRequest}: nothing passed within a day." : "The merge of {$pullRequest} was cancelled."),
            default => $armed->tells_only ? "Yak tells you when {$pullRequest} is ready to merge." : "{$pullRequest} merges when its CI passes.",
        };
    }
}
