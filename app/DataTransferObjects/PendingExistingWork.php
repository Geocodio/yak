<?php

namespace App\DataTransferObjects;

/**
 * The pull request or branch a new thread was asked to continue, before GitHub has confirmed it.
 */
final readonly class PendingExistingWork
{
    public function __construct(public ?int $pullRequest = null, public ?string $branch = null) {}

    /** What Yak is asked to do on a pull request when the person wrote nothing. */
    public static function defaultRequest(int $pullRequest): string
    {
        return "Continue #{$pullRequest}: fix the failed CI and address the open feedback. If nothing failed and nothing is open, change nothing and say in short what the pull request does and where it stands.";
    }

    public static function isDefaultRequest(?int $pullRequest, ?string $description): bool
    {
        return $pullRequest !== null && $description === self::defaultRequest($pullRequest);
    }
}
