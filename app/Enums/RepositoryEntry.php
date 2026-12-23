<?php

namespace App\Enums;

/**
 * Whether a person may use a repository in Yak, and what stands in the way when they may not.
 */
enum RepositoryEntry: string
{
    case Open = 'open';

    /** Nobody with a Yak account: a sender in Slack, Linear or email that Yak cannot match to a person. */
    case NoAccount = 'no_account';

    case GitHubNotConnected = 'github_not_connected';

    /** Yak has not read who can open the repository yet, or its last read is too old to trust. */
    case NotReadYet = 'not_read_yet';

    /** The person has no access on GitHub, or Yak does not know the repository. Both read the same to the person. */
    case Closed = 'closed';

    /** The reason for the person on a page of Yak. `Closed` never says whether the repository exists. */
    public function sentence(string $slug): string
    {
        return match ($this) {
            self::Open => '',
            self::NoAccount, self::GitHubNotConnected => 'Connect GitHub first, so Yak knows which repositories are yours.',
            self::NotReadYet => "Yak could not read yet who can open {$slug} on GitHub. Try again in a few minutes.",
            self::Closed => "You cannot open {$slug} on GitHub, or it is not on Yak.",
        };
    }
}
