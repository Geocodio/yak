<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;

/**
 * The shared template of every notice Yak sends by email: a status, a title, one sentence, buttons, and details when
 * there are any.
 */
abstract class NoticeMail extends Mailable
{
    /**
     * `tone` is `ok`, `warn` or `plain`. `buttons` maps a label to a URL; the first is the main action. A section is a
     * quoted text or a list of rows under its heading. `footer` says why the person gets the email.
     *
     * @return array{tone: string, badge: string, title: string, sentence: string, buttons: array<string, string>, sections?: array<string, string|list<array{text: string, detail: string, url?: string|null}>>, footer?: string|null}
     */
    abstract protected function notice(): array;

    public function content(): Content
    {
        return new Content(
            view: 'mail.notice',
            text: 'mail.notice-text',
            with: ['sections' => [], 'footer' => null, ...$this->notice()],
        );
    }
}
