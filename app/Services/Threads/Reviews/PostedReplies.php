<?php

namespace App\Services\Threads\Reviews;

use App\Models\ReviewAddressItem;

/**
 * The replies people sent to one pull request through Yak, under their own name. GitHub gives them back as comments of
 * that person, and they are no new feedback. Until GitHub's id of a reply is stored, its text tells it.
 */
final class PostedReplies
{
    /**
     * @param  array<int, true>  $ids
     * @param  array<string, true>  $texts
     */
    private function __construct(private readonly array $ids, private readonly array $texts) {}

    public static function on(string $prUrl): self
    {
        $replies = ReviewAddressItem::query()->where('pr_url', $prUrl)->where('source', 'teammate')
            ->whereNotNull('reply_decided_by_user_id')->whereIn('reply_status', ['posting', 'posted', 'failed'])
            ->get(['reply_github_id', 'reply_body']);

        return new self(
            array_fill_keys($replies->pluck('reply_github_id')->filter()->map(fn (mixed $id): int => (int) $id)->all(), true),
            array_fill_keys($replies->pluck('reply_body')->filter()->map(self::normalise(...))->all(), true),
        );
    }

    public function has(int $githubId, string $body): bool
    {
        return isset($this->ids[$githubId]) || isset($this->texts[self::normalise($body)]);
    }

    /** A reply that is not on a line starts with the name of the person it is for. */
    private static function normalise(string $body): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/^@\S+\s/', '', trim($body))));
    }
}
