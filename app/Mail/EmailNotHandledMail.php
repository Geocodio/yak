<?php

namespace App\Mail;

use App\Jobs\SendEmailAcknowledgmentJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Tells a Yak user why Yak did nothing with their email. Marked as an
 * automatic reply, so a well-behaved auto-responder does not answer it and
 * Yak drops any answer that comes back as `auto_submitted`.
 */
class EmailNotHandledMail extends NoticeMail implements ShouldQueue
{
    use Queueable;

    public const string REASON_WRONG_RECIPIENT = 'wrong_recipient';

    public const string REASON_UNVERIFIED = 'unverified';

    public const string REASON_DUPLICATE_FORWARD = 'duplicate_forward';

    public const string REASON_REPOSITORY = 'repository';

    public function __construct(
        public string $reason,
        public string $inboundAddress,
        public string $senderEmail,
        public ?string $subjectLine = null,
        public ?string $sentTo = null,
        public ?string $replyToMessageId = null,
        public ?string $threadUrl = null,
        public ?string $refusalSentence = null,
        public ?string $connectUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        $replyTo = (string) config('yak.channels.email.reply_to') ?: 'no-reply@' . SendEmailAcknowledgmentJob::domain();

        return new Envelope(
            subject: match ($this->reason) {
                self::REASON_WRONG_RECIPIENT, self::REASON_DUPLICATE_FORWARD, self::REASON_REPOSITORY => 'Re: ' . ($this->subjectLine ?? 'your email'),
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

    protected function notice(): array
    {
        return match ($this->reason) {
            self::REASON_WRONG_RECIPIENT => [
                'tone' => 'warn',
                'badge' => 'Not started',
                'title' => "Yak didn't act on \"{$this->subjectLine}\"",
                'sentence' => "It went to {$this->sentTo}. Yak only reads email sent to {$this->inboundAddress}. Forward it to {$this->inboundAddress} and Yak will start on it.",
                'buttons' => [],
            ],
            self::REASON_DUPLICATE_FORWARD => [
                'tone' => 'plain',
                'badge' => 'Already started',
                'title' => 'Yak already started on this email',
                'sentence' => 'It did not start another thread. To add something, reply on the thread, or write a new note above the forward and send it again.',
                'buttons' => array_filter(['Open thread in Yak' => $this->threadUrl]),
            ],
            self::REASON_REPOSITORY => [
                'tone' => 'warn',
                'badge' => 'Not started',
                'title' => "Yak didn't act on \"{$this->subjectLine}\"",
                'sentence' => (string) $this->refusalSentence,
                'buttons' => array_filter(['Connect GitHub' => $this->connectUrl]),
            ],
            default => [
                'tone' => 'warn',
                'badge' => 'Not verified',
                'title' => 'Yak could not verify an email sent from your address',
                'sentence' => "Yak got an email from {$this->senderEmail} but could not verify that you sent it, so it did nothing.",
                'buttons' => [],
                'sections' => [
                    'If you sent it, check two things and send it again' => [
                        ['text' => 'Yak is in To or Cc, not Bcc', 'detail' => 'Yak needs its address in a signed header.'],
                        ['text' => 'Your mail provider signs your outgoing mail', 'detail' => 'It must use DKIM for your domain.'],
                    ],
                    "If you didn't send it" => [
                        ['text' => "You don't have to do anything", 'detail' => 'Someone may have used your address. Yak ignored the email and nothing else happened.'],
                    ],
                ],
            ],
        };
    }
}
