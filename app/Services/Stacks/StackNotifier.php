<?php

namespace App\Services\Stacks;

use App\Channels\Slack\SlackText;
use App\Channels\Slack\UserLookup;
use App\Mail\ThreadNoticeMail;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadNotificationGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Tells the owner of a stack something needs them, by Slack and email. A
 * private stack's notice carries no title and no content.
 */
class StackNotifier
{
    public function __construct(private readonly ThreadNotificationGuard $guard, private readonly UserLookup $slack) {}

    public function notifyOwner(Thread $root, string $subject, ThreadNoticeMail $mail): void
    {
        $owner = User::query()->find($root->effectiveOwnerUserId());

        if ($owner !== null) {
            $this->notifyPerson($owner, $root, $subject, $mail);
        }
    }

    /**
     * Tells each person who asked that all of it is ready, by Slack and email. The Slack blocks follow a bold headline,
     * and a private stack's message leaves them out.
     *
     * @param  iterable<User>  $people
     * @param  list<array<string, mixed>>  $slackBlocks
     */
    public function notifyReady(Thread $root, iterable $people, string $subject, ThreadNoticeMail $mail, array $slackBlocks = []): void
    {
        foreach ($people as $person) {
            $this->notifyPerson($person, $root, $subject, $mail, $slackBlocks);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $slackBlocks
     */
    private function notifyPerson(User $owner, Thread $root, string $subject, ThreadNoticeMail $mail, array $slackBlocks = []): void
    {
        if (! $this->guard->mayNotify($owner, $root)) {
            return;
        }

        $notice = $root->isPrivate()
            ? 'A sub-thread of a private thread needs you. Open Yak to see it.'
            : "{$this->guard->pushTitle($root)}: {$subject}";

        $blocks = $root->isPrivate() || $slackBlocks === []
            ? []
            : [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*' . SlackText::escape($notice) . '*']], ...$slackBlocks];

        $this->sendSlack($owner, $notice, $blocks);

        try {
            Mail::to($owner->email)->send(clone $mail);
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Stack notice email failed', ['thread_id' => $root->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     */
    private function sendSlack(User $owner, string $notice, array $blocks): void
    {
        $token = (string) config('yak.channels.slack.bot_token');

        if ($token === '') {
            return;
        }

        try {
            $slackUserId = $this->slack->slackUserIdFor($owner);

            if ($slackUserId !== null) {
                Http::withToken($token)->post('https://slack.com/api/chat.postMessage', ['channel' => $slackUserId, 'text' => $notice] + ($blocks === [] ? [] : ['blocks' => $blocks]));
            }
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Stack notice Slack message failed', ['error' => $exception->getMessage()]);
        }
    }
}
