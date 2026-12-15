<?php

namespace App\DataTransferObjects;

/**
 * The pull request or branch a new thread was asked to continue, before GitHub has confirmed it.
 */
final readonly class PendingExistingWork
{
    public function __construct(public ?int $pullRequest = null, public ?string $branch = null) {}
}
