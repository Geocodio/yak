<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells an admin that a repository's data does not download.
 */
class DatasetProblemMail extends NoticeMail
{
    public function __construct(public string $repositoryName, public string $lastLine, public string $repositorySlug, public string $pause = '') {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "The data of {$this->repositoryName} does not download");
    }

    protected function notice(): array
    {
        return [
            'tone' => 'warn',
            'badge' => 'Data problem',
            'title' => "The data of {$this->repositoryName} does not download",
            'sentence' => ($this->pause === '' ? '' : "{$this->pause} ") . "Sandboxes keep the data they have. Retry on the server with: php artisan yak:dataset-fetch {$this->repositorySlug}",
            'buttons' => [],
            'sections' => $this->lastLine === '' ? [] : ['Last line of output' => $this->lastLine],
            'footer' => 'You get this because you are an admin of this Yak.',
        ];
    }
}
