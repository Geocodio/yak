<?php

namespace App\Mail;

use App\Jobs\SendEmailAcknowledgmentJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Tells a Yak user why Yak did nothing with their email. Marked as an
 * automatic reply, so a well-behaved auto-responder does not answer it and
 * Yak drops any answer that comes back as `auto_submitted`.
 */
class EmailNotHandledMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public const string REASON_WRONG_RECIPIENT = 'wrong_recipient';

    public const string REASON_UNVERIFIED = 'unverified';

    public const string REASON_DUPLICATE_FORWARD = 'duplicate_forward';

    public function __construct(
        public string $reason,
        public string $inboundAddress,
        public string $senderEmail,
        public ?string $subjectLine = null,
        public ?string $sentTo = null,
        public ?string $replyToMessageId = null,
        public ?string $threadUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        $replyTo = (string) config('yak.channels.email.reply_to') ?: 'no-reply@' . SendEmailAcknowledgmentJob::domain();

        return new Envelope(
            subject: match ($this->reason) {
                self::REASON_WRONG_RECIPIENT, self::REASON_DUPLICATE_FORWARD => 'Re: ' . ($this->subjectLine ?? 'your email'),
                default => 'Yak could not verify an email sent from your address',
            },
            replyTo: [new Address($replyTo)],
        );
    }

    public function headers(): Headers
    {
        return new Headers(
            references: $this->replyToMessageId !== null ? [$this->replyToMessageId] : [],
            text: [
                ...($this->replyToMessageId !== null ? ['In-Reply-To' => "<{$this->replyToMessageId}>"] : []),
                'Auto-Submitted' => 'auto-replied',
            ],
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'mail.email-not-handled-text',
            with: [
                'isWrongRecipient' => $this->reason === self::REASON_WRONG_RECIPIENT,
                'isDuplicateForward' => $this->reason === self::REASON_DUPLICATE_FORWARD,
                'threadUrl' => $this->threadUrl,
                'inboundAddress' => $this->inboundAddress,
                'senderEmail' => $this->senderEmail,
                'subjectLine' => $this->subjectLine,
                'sentTo' => $this->sentTo,
            ],
        );
    }
}
