<?php

namespace App\Services;

use App\Channels\Slack\UserLookup;
use App\Mail\NoticeMail;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends one notice to people by email and, when they allow it, by Slack direct message. A delivery that
 * fails is logged and never stops the others.
 */
class PersonMessages
{
    /**
     * @param  list<User>  $recipients
     */
    public function send(array $recipients, string $text, NoticeMail $mail): void
    {
        $token = (string) config('yak.channels.slack.bot_token');

        foreach (collect($recipients)->unique('id') as $user) {
            $this->sendMail($user, $mail);

            if (! $user->direct_messages_enabled) {
                continue;
            }

            $slackUserId = app(UserLookup::class)->slackUserIdFor($user);

            if ($slackUserId === null || $token === '') {
                continue;
            }

            try {
                $response = Http::withToken($token)->post('https://slack.com/api/chat.postMessage', ['channel' => $slackUserId, 'text' => $text]);

                if ($response->json('ok') !== true) {
                    Log::channel('yak')->warning('A direct message was not delivered', ['user_id' => $user->id, 'error' => $response->json('error')]);
                }
            } catch (Throwable $exception) {
                Log::channel('yak')->warning('A direct message was not delivered', ['user_id' => $user->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    private function sendMail(User $user, NoticeMail $mail): void
    {
        try {
            Mail::to($user->email)->send(clone $mail);
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('An email was not delivered', ['user_id' => $user->id, 'error' => $exception->getMessage()]);
        }
    }
}
