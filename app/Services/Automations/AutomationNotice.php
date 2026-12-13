<?php

namespace App\Services\Automations;

use App\Channels\Slack\UserLookup;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Threads\ThreadNotificationGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Tells people about an automation: push when there is a thread to open, then Slack when the person
 * takes direct messages and Yak can find them there, else email. A private thread's notice carries no text.
 */
class AutomationNotice
{
    public function __construct(
        private readonly ThreadPush $push,
        private readonly ThreadNotificationGuard $guard,
        private readonly UserLookup $slack,
    ) {}

    /**
     * The result of a run goes to everybody in "Tell", else to the person it ran for.
     */
    public function tellResult(AutomationRun $run, Thread $thread, string $headline): void
    {
        $this->send($this->recipients($run), "{$run->automation->name}: {$headline}", $thread);
    }

    /**
     * Something about the automation itself needs its creator: it paused, or a check cannot read a number.
     */
    public function tellCreator(Automation $automation, string $sentence, ?Thread $thread = null): void
    {
        $creator = User::query()->find($automation->created_by_user_id);

        if ($creator !== null) {
            $this->send([$creator], "{$automation->name}: {$sentence}", $thread);
        }
    }

    /**
     * @return list<User>
     */
    private function recipients(AutomationRun $run): array
    {
        $ids = $run->automation->tell_user_ids !== [] ? $run->automation->tell_user_ids : array_filter([$run->acts_for_user_id]);

        return array_values(User::query()->whereIn('id', $ids)->get()->all());
    }

    /**
     * @param  list<User>  $people
     */
    private function send(array $people, string $text, ?Thread $thread): void
    {
        foreach ($people as $person) {
            if ($thread !== null && ! $this->guard->mayNotify($person, $thread)) {
                continue;
            }

            $notice = $thread?->isPrivate() ? 'An automation has something for you. Open Yak to read it.' : $text;

            if ($thread !== null) {
                $this->push->send(PushEvent::NeedsYou, $thread, [$person], $text);
            }

            $this->sendByChat($person, $notice);
        }
    }

    private function sendByChat(User $person, string $notice): void
    {
        try {
            $token = (string) config('yak.channels.slack.bot_token');
            $slackUserId = $person->direct_messages_enabled && $token !== '' ? $this->slack->slackUserIdFor($person) : null;

            if ($slackUserId !== null) {
                Http::withToken($token)->post('https://slack.com/api/chat.postMessage', ['channel' => $slackUserId, 'text' => $notice]);

                return;
            }

            Mail::raw($notice, fn ($message) => $message->to($person->email)->subject('Yak automation'));
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Automation notice failed', ['error' => $exception->getMessage()]);
        }
    }
}
