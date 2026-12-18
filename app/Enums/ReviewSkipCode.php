<?php

namespace App\Enums;

/**
 * Why Yak did not review a pull request. `message()` is the sentence the enqueue check has always given.
 */
enum ReviewSkipCode: string
{
    case RepositoryInactive = 'repository_inactive';
    case ReviewDisabled = 'review_disabled';
    case Draft = 'draft';
    case YakAuthoredSelfReviewOff = 'yak_authored_self_review_off';
    case Fork = 'fork';
    case BotInPublicRepository = 'bot_in_public_repository';
    case AuthorNotAllowed = 'author_not_allowed';

    public function message(): string
    {
        return match ($this) {
            self::RepositoryInactive => 'repo not registered or inactive',
            self::ReviewDisabled => 'pr review disabled on repo',
            self::Draft => 'draft PR',
            self::YakAuthoredSelfReviewOff => 'yak-authored PR',
            self::Fork => 'pull requests from forks are not reviewed',
            self::BotInPublicRepository => 'a bot pull request in a public repo is not reviewed',
            self::AuthorNotAllowed => 'the author is not a linked Yak user and has no write access',
        };
    }

    /**
     * The words a chip uses.
     */
    public function label(): string
    {
        return match ($this) {
            self::RepositoryInactive => 'Repository not registered or inactive',
            self::ReviewDisabled => 'Reviews are off for this repository',
            self::Draft => 'Draft',
            self::YakAuthoredSelfReviewOff => 'Yak-authored, self-review off',
            self::Fork => 'From a fork',
            self::BotInPublicRepository => 'Bot pull request in a public repository',
            self::AuthorNotAllowed => 'Author is not allowed to start Yak',
        };
    }
}
