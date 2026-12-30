<?php

namespace App\Services\Threads\Reviews;

use App\Models\ReviewAddressItem;
use App\Models\User;

/**
 * The replies people sent to one pull request through Yak, under their own name. GitHub gives them back as comments of
 * that person, and they are no new feedback. Until GitHub's id of a reply is
 * stored, its text and who sent it tell it: the same words of anybody else are their own comment.
 */
final class PostedReplies
{
    /**
     * @param  array<int, true>  $ids
     * @param  array<string, true>  $texts  the replies without an id, by {@see self::text()}
     */
    private function __construct(private readonly array $ids, private readonly array $texts) {}

    public static function on(string $prUrl): self
    {
        $replies = ReviewAddressItem::query()->where('pr_url', $prUrl)->where('source', 'teammate')
            ->whereNotNull('reply_decided_by_user_id')->whereIn('reply_status', ['posting', 'posted', 'failed'])
            ->get(['reply_github_id', 'reply_body', 'reply_decided_by_user_id']);
        $unsure = $replies->whereNull('reply_github_id')->whereNotNull('reply_body');
        $logins = $unsure->isEmpty() ? collect() : User::query()->whereKey($unsure->pluck('reply_decided_by_user_id')->unique())->pluck('github_login', 'id');

        return new self(
            array_fill_keys($replies->pluck('reply_github_id')->filter()->map(fn (mixed $id): int => (int) $id)->all(), true),
            array_fill_keys($unsure->map(fn (ReviewAddressItem $reply): string => self::text((string) $logins->get($reply->reply_decided_by_user_id), (string) $reply->reply_body))->all(), true),
        );
    }

    public function has(int $githubId, string $author, string $body): bool
    {
        return isset($this->ids[$githubId]) || isset($this->texts[self::text($author, $body)]);
    }

    /** A reply that is not on a line starts with the name of the person it is for. */
    private static function text(string $author, string $body): string
    {
        return strtolower($author) . ' ' . trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/^@\S+\s/', '', trim($body))));
    }
}
