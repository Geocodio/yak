<?php

namespace App\Channels\Email;

use App\Channels\Slack\UserLookup;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Tells a Yak user in Slack that Yak ignored an email from one of their
 * addresses, so a drop never looks like Yak is broken. The sender may be
 * spoofed, so this never replies by email; Slack reaches the real owner.
 * At most one message per address per reason per hour, so a spoofing
 * attempt cannot flood anyone. Mail from addresses that belong to no Yak
 * user never gets here. Best effort: a Slack failure is reported, never
 * thrown.
 */
class DroppedEmailNotifier
{
    public function __construct(private readonly UserLookup $users) {}

    public function verificationFailed(User $user, InboundEmail $email): void
    {
        $this->send($user, $email, 'dkim', 'An email claiming to be from ' . $this->escape($email->fromEmail) . ' failed sender verification, so Yak ignored it. Subject: ' . $this->escape($email->subject));
    }

    public function wrongRecipient(User $user, InboundEmail $email, string $inboundAddress): void
    {
        $sentTo = $this->addressOnYaksDomain($email->recipients, $inboundAddress);

        $this->send($user, $email, 'recipient', sprintf(
            'Yak got your email "%s"%s, but it only takes email at %s, so it did nothing. Forward it there instead.',
            $this->escape($email->subject),
            $sentTo === null ? '' : ' at ' . $this->escape($sentTo),
            $inboundAddress,
        ));
    }

    private function send(User $user, InboundEmail $email, string $reason, string $text): void
    {
        try {
            $token = (string) config('yak.channels.slack.bot_token');

            if ($token === '' || ! $user->direct_messages_enabled) {
                return;
            }

            $slackUserId = $this->users->slackUserIdFor($user);

            if ($slackUserId === null || ! Cache::add("email-dropped-dm:{$reason}:{$email->fromEmail}", true, 3600)) {
                return;
            }

            $response = Http::withToken($token)->post('https://slack.com/api/chat.postMessage', [
                'channel' => $slackUserId,
                'text' => $text,
            ]);

            if ($response->json('ok') !== true) {
                Log::channel('yak')->warning('Dropped email DM was not delivered', ['reason' => $reason, 'error' => $response->json('error')]);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The address the person actually used on Yak's inbound domain, which
     * is how this email reached Yak at all.
     *
     * @param  list<string>  $recipients
     */
    private function addressOnYaksDomain(array $recipients, string $inboundAddress): ?string
    {
        $domain = strstr($inboundAddress, '@');

        foreach ($recipients as $recipient) {
            if ($domain !== false && str_ends_with($recipient, $domain)) {
                return $recipient;
            }
        }

        return null;
    }

    /**
     * The subject and addresses come from whoever sent the email, so escape
     * Slack's control characters: an unescaped `<https://x|text>` would
     * render as a link and `<!channel>` as a mention.
     */
    private function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }
}
