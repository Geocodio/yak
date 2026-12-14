<?php

namespace App\DataTransferObjects;

/**
 * A branch that exists on GitHub and that a new thread continues, with its open pull request when it has one.
 */
final readonly class ExistingWork
{
    /**
     * @param  array<string, mixed>|null  $pullRequest  as GitHub's REST API returns it
     */
    public function __construct(public string $branch, public ?array $pullRequest = null) {}

    public function pullRequestNumber(): ?int
    {
        return isset($this->pullRequest['number']) ? (int) $this->pullRequest['number'] : null;
    }
}
