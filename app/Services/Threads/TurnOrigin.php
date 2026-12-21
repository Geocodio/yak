<?php

namespace App\Services\Threads;

use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Connections\ConnectionReadyTurn;
use Illuminate\Support\Str;

/**
 * Who sent the messages of the thread's current turn. The turn is from a person only when it has messages and every one
 * has a Yak user as author and a source that means somebody typed or clicked in Yak. Anything else, a missing author or an
 * unknown source included, is not a person. Yak's line that a connection is ready counts as the click on its card. A recovery message carries no new content, so it is left out.
 */
final class TurnOrigin
{
    /** The sources of text that a person typed or clicked in Yak. */
    public const array PERSON_SOURCES = ['thread', 'dashboard', 'cli', 'teleport', 'app'];

    private const array REVIEW_SOURCES = ['github', 'github_review', 'repository_research', 'preview_repair'];

    /** @param list<int> $authorIds the Yak users who wrote the messages of the turn */
    private function __construct(private readonly bool $isPerson, private readonly string $source, private readonly array $authorIds) {}

    public static function for(Thread $thread): self
    {
        $runId = $thread->runs()->latest('id')->value('id');
        $messages = $runId === null ? collect() : ThreadTurnMessage::query()->where('task_run_id', $runId)->where(fn ($query) => $query->whereNull('intent')->orWhere('intent', '!=', RunnerRecovery::INTENT))->get(['source', 'send_key', 'author_user_id']);
        $existing = User::query()->whereIn('id', $messages->pluck('author_user_id')->filter())->pluck('id')->all();
        $offender = $messages->first(fn (ThreadTurnMessage $message): bool => ! (in_array($message->source, self::PERSON_SOURCES, true) || ConnectionReadyTurn::isFor($message)) || ! in_array($message->author_user_id, $existing, true));

        return new self($messages->isNotEmpty() && $offender === null, (string) ($offender->source ?? ''), array_values($existing));
    }

    public function isPerson(): bool
    {
        return $this->isPerson;
    }

    /** @return list<int> */
    public function authorIds(): array
    {
        return $this->authorIds;
    }

    public function label(): string
    {
        return match (true) {
            $this->source === 'sentry' => 'a Sentry alert',
            $this->source === 'automation' => 'an automation',
            in_array($this->source, self::REVIEW_SOURCES, true) => 'a review request',
            default => 'Yak',
        };
    }

    /**
     * The line under a held step's card when nobody typed the request, or null when a person did.
     */
    public static function footer(Thread $thread): ?string
    {
        $notified = self::notified($thread);

        return $notified === null ? null : "Started by {$notified['originLabel']}" . ($notified['ownerName'] === null ? '' : " · {$notified['ownerName']} notified");
    }

    /**
     * What started the current turn and the first name of the owner told about its held step, or null when a person typed the request.
     *
     * @return array{originLabel: string, ownerName: ?string}|null
     */
    public static function notified(Thread $thread): ?array
    {
        $origin = self::for($thread);

        if ($origin->isPerson()) {
            return null;
        }

        $owner = $thread->rootThread()->owner;

        return ['originLabel' => $origin->label(), 'ownerName' => $owner === null ? null : Str::before($owner->name, ' ')];
    }
}
