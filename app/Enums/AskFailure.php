<?php

namespace App\Enums;

/**
 * Why a question got no answer, as one sentence for the person who asked.
 */
enum AskFailure: string
{
    case NoAccount = 'no_account';
    case AccountRefused = 'account_refused';
    case AccountLimit = 'account_limit';
    case DidNotStart = 'did_not_start';
    case TookTooLong = 'took_too_long';
    case Broke = 'broke';
    case PullRequestUnreadable = 'pull_request_unreadable';

    /** Whether another account, or a new token, is the way out. */
    public function isAboutAccount(): bool
    {
        return in_array($this, [self::NoAccount, self::AccountRefused, self::AccountLimit], true);
    }

    public function sentence(): string
    {
        return match ($this) {
            self::NoAccount => 'No Claude account is ready for this conversation. Pick one in Settings.',
            self::AccountRefused => 'Claude refused the account of this conversation. Its token may have expired. Renew it or pick another account in Settings.',
            self::AccountLimit => 'The Claude account of this conversation is at its limit. Wait until it resets or pick another account in Settings.',
            self::DidNotStart => 'Yak could not start. Ask again in a moment.',
            self::TookTooLong => 'This took too long, so Yak stopped. Ask a smaller question, or start a thread.',
            self::Broke => 'Something went wrong before the answer was ready. Ask again.',
            self::PullRequestUnreadable => 'Yak could not read the pull request from GitHub. Ask again in a moment.',
        };
    }
}
