<?php

namespace App\Services\Ssh;

/**
 * What a redeemed terminal token entitles: one user opening one shell from one origin, in the sandbox of a thread or in a
 * running copy of a review. The two count their ids apart, so an id means nothing without its type.
 */
final readonly class TerminalGrant
{
    public const string THREAD = 'thread';

    public const string REVIEW_COPY = 'review_copy';

    /**
     * @param  self::THREAD|self::REVIEW_COPY  $type
     */
    public function __construct(
        public int $userId,
        public string $type,
        public int $targetId,
        public string $origin,
    ) {}

    /** The id when the grant is of this type, else null. */
    public function idOf(string $type): ?int
    {
        return $this->type === $type ? $this->targetId : null;
    }
}
