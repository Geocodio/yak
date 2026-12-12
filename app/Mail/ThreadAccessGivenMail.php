<?php

namespace App\Mail;

use App\Models\Thread;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells a person that the private thread they asked for is open to them. The
 * title of a private thread never leaves Yak, so the mail does not name it.
 */
class ThreadAccessGivenMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public string $ownerName;

    public string $threadUrl;

    public function __construct(User $owner, Thread $thread)
    {
        $this->ownerName = $owner->name;
        $this->threadUrl = route('threads.show', $thread);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->ownerName} gave you access to a thread");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.thread-access-given', text: 'mail.thread-access-given-text');
    }
}
