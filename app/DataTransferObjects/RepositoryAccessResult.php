<?php

namespace App\DataTransferObjects;

/**
 * `$cause` says why access is missing: `not_in_yak` (the GitHub app can see the repository, Yak has no active
 * repository for it) or `inactive` (Yak has the repository but it is switched off) or `app_missing` (the GitHub app cannot see it). `$github` carries light facts when the app can see it.
 *
 * @phpstan-type GitHubFacts array{description: ?string, isPrivate: bool, language: ?string, defaultBranch: ?string, pushedAt: ?string}
 */
final readonly class RepositoryAccessResult
{
    public const string NOT_IN_YAK = 'not_in_yak';

    public const string APP_MISSING = 'app_missing';

    public const string INACTIVE = 'inactive';

    /**
     * @param  GitHubFacts|null  $github
     */
    public function __construct(
        public bool $allowed,
        public ?string $reason = null,
        public ?string $cause = null,
        public ?array $github = null,
        public ?string $repositorySlug = null,
    ) {}

    /**
     * What the agent reads when a tool is refused for lack of access. The thread shows the person the card that fixes it.
     */
    public function agentMessage(string $slug): string
    {
        $card = match ($this->cause) {
            self::NOT_IN_YAK => "{$slug} is not connected to Yak yet. The thread now shows the person a card to connect it, and an admin does that.",
            self::INACTIVE => "{$slug} is switched off in Yak. The thread now shows the person a card to turn it back on, and an admin does that.",
            default => "The Yak GitHub app cannot see {$slug}. The thread now shows the person a card to install the GitHub app on it.",
        };

        return "Yak cannot reach {$slug}. {$card} Yak continues this request by itself once the repository is connected. End your reply briefly, say that you wait for {$slug}, and do not tell the person to change GitHub settings.";
    }
}
