<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells the owner of a private thread that it moved to a project after they moved its issue in Linear, or asks them
 * whether it may. The title of a private thread never leaves Yak, so the mail names the issue.
 */
class ProjectMoveMail extends NoticeMail
{
    public function __construct(public string $projectName, public string $issueIdentifier, public string $threadUrl, public bool $isQuestion) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->headline());
    }

    public function headline(): string
    {
        return $this->isQuestion
            ? "Move your private thread to {$this->projectName}?"
            : "Your private thread is in {$this->projectName} now";
    }

    public function sentence(): string
    {
        return $this->isQuestion
            ? "{$this->issueIdentifier} is in {$this->projectName} in Linear. The whole team sees the threads of a project, so Yak asks you first. Nothing moved yet."
            : "You moved {$this->issueIdentifier} in Linear, and the thread went along. The whole team sees the threads of a project. You can undo this in the thread.";
    }

    protected function notice(): array
    {
        return [
            'tone' => 'plain',
            'badge' => 'Project',
            'title' => $this->headline(),
            'sentence' => $this->sentence(),
            'buttons' => [$this->isQuestion ? 'Answer in the thread' : 'Open the thread to undo' => $this->threadUrl],
            'footer' => 'You get this because you own the thread.',
        ];
    }
}
