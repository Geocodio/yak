<?php

namespace App\Services\Threads\Repos;

use App\DataTransferObjects\RepositoryAccessResult;
use App\Models\Thread;
use App\Models\User;
use App\Services\Push\RepositoryRequestPush;

/**
 * What a person does on the card of a repository Yak cannot reach: ask the admins to connect it, or check again.
 * Both start from a fresh access check, so a repository that became reachable meanwhile continues the thread.
 */
class RepositoryAccessRequests
{
    /** Admins are asked again no sooner than this. */
    private const int ASK_AGAIN_AFTER_MINUTES = 60;

    public function __construct(
        private readonly RepositoryAccess $access,
        private readonly RepositoryCardPublisher $cards,
        private readonly RepositoryConnection $connection,
        private readonly RepositoryRequestPush $push,
    ) {}

    /**
     * Notifies every admin once and puts the asker, and the admins who got a notification, on the card. A repeat ask within the hour changes nothing.
     */
    public function ask(Thread $thread, User $asker, string $slug): void
    {
        $result = $this->access->check($slug, $thread);

        if ($result->allowed) {
            $this->connection->continueThread($thread, $slug);

            return;
        }

        $card = $this->cards->latest($thread->id, $slug);

        if ($card === null || $card['state'] !== 'no_access') {
            return;
        }

        $askedAt = isset($card['askedAt']) ? now()->parse($card['askedAt']) : null;

        if ($askedAt !== null && $askedAt->gt(now()->subMinutes(self::ASK_AGAIN_AFTER_MINUTES))) {
            return;
        }

        $url = $result->cause === RepositoryAccessResult::INACTIVE && $result->repositorySlug !== null
            ? route('repos.edit', $result->repositorySlug, absolute: false)
            : route('repos.create', ['repo' => $card['repo'], 'thread' => $thread->public_id], absolute: false);

        $notified = array_values($this->cards->adminsFor($result)->where('id', '!=', $asker->id)
            ->filter(fn (User $admin): bool => $this->push->send($admin, $asker, (string) $card['repo'], $url))
            ->map(fn (User $admin): array => ['id' => $admin->id, 'name' => $admin->name])
            ->all());

        if ($notified === []) {
            if (! ($card['noAdminNotified'] ?? false)) {
                $this->cards->publishDenied($thread->id, (string) $card['repo'], (string) $card['role'], $card['reason'], $result, noAdminNotified: true);
            }

            return;
        }

        $this->cards->publishDenied($thread->id, (string) $card['repo'], (string) $card['role'], $card['reason'], $result, ['id' => $asker->id, 'name' => $asker->name], now()->toIso8601String(), $notified);
    }

    /**
     * Runs the access check again and shows what it finds; who asked stays on the card.
     */
    public function check(Thread $thread, string $slug): void
    {
        $result = $this->access->check($slug, $thread);

        if ($result->allowed) {
            $this->connection->continueThread($thread, $slug);

            return;
        }

        $card = $this->cards->latest($thread->id, $slug);

        if ($card === null || $card['state'] !== 'no_access') {
            return;
        }

        $this->cards->publishDenied($thread->id, (string) $card['repo'], (string) $card['role'], $card['reason'], $result);
    }
}
