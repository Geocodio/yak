<?php

namespace App\Services\Automations;

use App\Channels\Slack\UserLookup;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\Thread;
use App\Models\User;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Threads\ThreadNotificationGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells people about an automation: push when there is a thread to open, then Slack when the person
 * takes direct messages and Yak can find them there, else email. The email of a thread that read a sensitive connection carries no text.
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
     * Something about the automation needs one given person, not its creator: push when there is a thread, then Slack, else email.
     */
    public function tellUser(User $person, Automation $automation, string $sentence, ?Thread $thread = null): void
    {
        $this->send([$person], "{$automation->name}: {$sentence}", $thread);
    }

    /**
     * Right away: the run asked a question in its thread and waits for an answer.
     */
    public function questionAsked(AutomationRun $run, Thread $thread, string $question): void
    {
        $this->send($this->recipients($run), "{$run->automation->name} has a question: " . Str::limit(trim($question), 140), $thread);
    }

    /**
     * Right away: a draft waits for a person to start it or skip it.
     */
    public function draftWaiting(Automation $automation, AutomationDraft $draft, ?Thread $thread = null): void
    {
        $this->send($this->peopleToTell($automation), "{$automation->name} has a draft waiting: " . Str::limit($draft->title, 140), $thread);
    }

    /**
     * Right away: the run suggests a change to its own settings, which a person accepts or dismisses.
     */
    public function suggestion(Automation $automation, AutomationSuggestion $suggestion, ?Thread $thread = null): void
    {
        $this->send($this->peopleToTell($automation), "{$automation->name} suggests a change to {$suggestion->setting}: " . Str::limit($suggestion->why, 140), $thread);
    }

    /**
     * Right away: the automation paused itself or was paused by a guardrail.
     */
    public function paused(Automation $automation, string $reason, ?Thread $thread = null): void
    {
        $this->send($this->peopleToTell($automation), "{$automation->name} paused. {$reason}", $thread);
    }

    /**
     * Right away: a run failed.
     */
    public function failed(AutomationRun $run, string $sentence, ?Thread $thread = null): void
    {
        $this->send($this->recipients($run), "{$run->automation->name} failed. {$sentence}", $thread ?? $run->thread);
    }

    /**
     * Right away: the automation finished itself, because its work is done and it turned itself off.
     */
    public function finishedItself(AutomationRun $run, ?string $headline = null, ?Thread $thread = null): void
    {
        $text = "{$run->automation->name} finished itself." . ($headline === null || trim($headline) === '' ? '' : ' ' . trim($headline));

        $this->send($this->recipients($run), $text, $thread ?? $run->thread);
    }

    /**
     * The daily digest: a push to its thread, then, by the person's choice, Slack with email as the fallback, or email.
     * The summary carries counts only, so it is safe to send also when the thread is private.
     */
    public function deliverDigest(User $person, string $summary, ?Thread $thread, string $channel): void
    {
        if ($thread !== null && $this->guard->mayNotify($person, $thread)) {
            $this->push->send(PushEvent::NeedsYou, $thread, [$person], $summary);
        }

        if ($channel !== 'yak') {
            $this->sendByChat($person, $summary, $summary, $channel === 'email');
        }
    }

    /**
     * Whoever the automation tells: its tell list, else its creator.
     *
     * @return list<User>
     */
    private function peopleToTell(Automation $automation): array
    {
        $ids = $automation->tell_user_ids !== [] ? $automation->tell_user_ids : array_filter([$automation->created_by_user_id]);

        return array_values(User::query()->whereIn('id', $ids)->get()->all());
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

            if ($thread !== null) {
                $this->push->send(PushEvent::NeedsYou, $thread, [$person], $text);
            }

            $this->sendByChat($person, $text, emailText: $thread !== null && $this->guard->hidesContent($thread) ? 'An automation has something for you. Open Yak to read it.' : $text);
        }
    }

    private function sendByChat(User $person, string $slackText, string $emailText, bool $isEmailOnly = false): void
    {
        try {
            $token = (string) config('yak.channels.slack.bot_token');
            $slackUserId = ! $isEmailOnly && $person->direct_messages_enabled && $token !== '' ? $this->slack->slackUserIdFor($person) : null;

            if ($slackUserId !== null) {
                Http::withToken($token)->post('https://slack.com/api/chat.postMessage', ['channel' => $slackUserId, 'text' => $slackText]);

                return;
            }

            Mail::raw($emailText, fn ($message) => $message->to($person->email)->subject('Yak automation'));
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Automation notice failed', ['error' => $exception->getMessage()]);
        }
    }
}
