<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells a person their Claude account needs attention.
 */
class AccountProblemMail extends NoticeMail
{
    public function __construct(public string $headline, public string $badge, public string $sentence) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->headline);
    }

    protected function notice(): array
    {
        return [
            'tone' => 'warn',
            'badge' => $this->badge,
            'title' => $this->headline,
            'sentence' => $this->sentence,
            'buttons' => ['Open Claude accounts' => route('settings.claude-accounts')],
            'footer' => 'You get this because you own, manage or use this Claude account.',
        ];
    }
}
