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
 * Tells the owner of a private thread that a teammate asks for access. The
 * title of a private thread never leaves Yak, so the mail does not name it.
 * The link only opens the thread: mail scanners follow links too.
 */
class ThreadAccessRequestedMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public string $personName;

    public string $personEmail;

    public string $threadUrl;

    public function __construct(User $person, Thread $thread)
    {
        $this->personName = $person->name;
        $this->personEmail = $person->email;
        $this->threadUrl = route('threads.show', $thread);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->personName} asks for access to your thread");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.thread-access-requested', text: 'mail.thread-access-requested-text');
    }
}
