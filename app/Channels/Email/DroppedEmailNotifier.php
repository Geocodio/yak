<?php

namespace App\Channels\Email;

use App\Channels\RepositoryEntryReply;
use App\Mail\EmailNotHandledMail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * Emails a Yak user back when Yak ignored mail from one of their confirmed
 * addresses, so a drop never looks like Yak is broken. The reply goes to
 * the confirmed address, so a forged sender cannot redirect it. Mail from
 * addresses that belong to no Yak user never gets here. At most one reply
 * per address per reason per hour, so neither a spoofing attempt nor a
 * mail loop can flood anyone. Best effort: a mail failure is reported,
 * never thrown.
 */
class DroppedEmailNotifier
{
    /**
     * The sender proved the email is theirs (DKIM signed for the address
     * they used), so the reply can quote it and thread under it.
     */
    public function wrongRecipient(InboundEmail $email, string $sentTo, string $inboundAddress): void
    {
        $this->send($email, 'recipient', new EmailNotHandledMail(
            reason: EmailNotHandledMail::REASON_WRONG_RECIPIENT,
            inboundAddress: $inboundAddress,
            senderEmail: $email->fromEmail,
            subjectLine: $email->subject,
            sentTo: $sentTo,
            replyToMessageId: $email->messageId,
        ));
    }

    /**
     * Anyone can claim the address, so the reply carries nothing the
     * sender wrote: a forged email cannot become a message from Yak.
     */
    public function verificationFailed(InboundEmail $email, string $inboundAddress): void
    {
        $this->send($email, 'dkim', new EmailNotHandledMail(
            reason: EmailNotHandledMail::REASON_UNVERIFIED,
            inboundAddress: $inboundAddress,
            senderEmail: $email->fromEmail,
        ));
    }

    /**
     * The sender forwarded a mail Yak already works on. The reply links the thread that exists.
     */
    public function duplicateForward(InboundEmail $email, string $fingerprint, string $threadUrl, string $inboundAddress): void
    {
        $this->send($email, "forward:{$fingerprint}", new EmailNotHandledMail(
            reason: EmailNotHandledMail::REASON_DUPLICATE_FORWARD,
            inboundAddress: $inboundAddress,
            senderEmail: $email->fromEmail,
            subjectLine: $email->subject,
            replyToMessageId: $email->messageId,
            threadUrl: $threadUrl,
        ));
    }

    /**
     * The sender may not use the repository of their request. The reply says so in the words of Slack and Linear and
     * names a repository only when the sender named it.
     */
    public function repositoryRefused(InboundEmail $email, RepositoryEntryReply $reply, string $inboundAddress): void
    {
        $this->send($email, "repository:{$reply->entry->value}", new EmailNotHandledMail(
            reason: EmailNotHandledMail::REASON_REPOSITORY,
            inboundAddress: $inboundAddress,
            senderEmail: $email->fromEmail,
            subjectLine: $email->subject,
            replyToMessageId: $email->messageId,
            refusalSentence: $reply->plain(),
            connectUrl: $reply->needsGitHub() ? $reply->connectUrl() : null,
        ));
    }

    private function send(InboundEmail $email, string $reason, EmailNotHandledMail $mail): void
    {
        try {
            if (! Cache::add("email-dropped-reply:{$reason}:{$email->fromEmail}", true, 3600)) {
                return;
            }

            Mail::to($email->fromEmail)->queue($mail);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
