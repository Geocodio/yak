<?php

namespace App\Services\Threads\Reviews;

use App\Models\ReviewAddressItem;
use App\Models\Thread;
use Illuminate\Support\Str;

/**
 * The text of a reply Yak posts by itself. In a public repository, or one that became public after the turn, the
 * server writes it from a fixed set: the agent's reply and reason never leave, so a private name cannot reach a public
 * pull request. A person posting a reply by hand is the only way free text goes out there.
 */
final class ReviewReplyBody
{
    public const NOT_FIXING = 'Not fixing this.';

    /**
     * Whether the thread is limited as a public repository is, judged now and not when the turn started.
     */
    public static function isLimited(?Thread $thread): bool
    {
        return $thread === null || $thread->hasPublicRepoLimits() || $thread->lostPrivateAccess();
    }

    /**
     * A commit sha cut to seven characters, or null when it is not one.
     */
    public static function shortSha(?string $sha): ?string
    {
        return $sha !== null && preg_match('/^[0-9a-f]{7,40}$/i', $sha) === 1 ? Str::substr($sha, 0, 7) : null;
    }

    public static function for(ReviewAddressItem $item, ?string $sha, bool $isLimited): string
    {
        $isWontFix = $item->status === 'wont_fix';
        $short = self::shortSha($sha);

        if ($isLimited) {
            return $isWontFix ? self::NOT_FIXING : 'Fixed' . ($short === null ? '' : " in {$short}") . '.';
        }

        return $item->reply_body ?? ($isWontFix
            ? 'Not fixing this: ' . ($item->why ?? 'decided in the thread.')
            : 'Fixed' . ($short === null ? '' : " in {$short}") . ($item->why === null ? '.' : ": {$item->why}"));
    }
}
