<?php

namespace App\Services\Threads;

use App\DataTransferObjects\TurnSpeaker;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Who sent the messages of the thread's current turn. The turn is from a person only when it has messages and every one
 * has a Yak user as author and a source that means somebody typed or clicked in Yak. Anything else, a missing author or an
 * unknown source included, is not a person. The text of a connection card has the origin of the work it goes on with. A
 * recovery message carries no new content, and a skipped filming only Yak's fixed text, so both are left out.
 */
final class TurnOrigin
{
    /** The sources of text that a person typed or clicked in Yak. */
    public const array PERSON_SOURCES = ['thread', 'dashboard', 'cli', 'teleport', 'app'];

    private const array REVIEW_SOURCES = ['github_review', 'repository_research', 'preview_repair'];

    /** @param list<int> $authorIds the Yak users who wrote the messages of the turn */
    private function __construct(private readonly bool $isPerson, private readonly bool $isSentryAlert, private readonly string $source, private readonly array $authorIds) {}

    public static function for(Thread $thread): self
    {
        $runId = $thread->runs()->latest('id')->value('id');
        $messages = self::messagesOf($runId);
        $visited = $runId === null ? [] : [$runId];
        $deciding = self::decidingMessages($thread, $messages, $visited);
        $existing = User::query()->whereIn('id', $messages->concat($deciding)->pluck('author_user_id')->filter())->pluck('id')->all();
        $offenders = $deciding->filter(fn (ThreadTurnMessage $message): bool => ! in_array($message->source, self::PERSON_SOURCES, true) || ! in_array($message->author_user_id, $existing, true));

        return new self($deciding->isNotEmpty() && $offenders->isEmpty(), $offenders->isNotEmpty() && $offenders->every(fn (ThreadTurnMessage $message): bool => $message->source === TurnSpeaker::SENTRY_SOURCE), (string) ($offenders->first()->source ?? ''), array_values($existing));
    }

    /**
     * The messages that say whose turn this is. The text of a connection card goes on with earlier work, so it never
     * decides itself: the other messages of its turn do, else those of the turn that asked for the card, back to the first
     * turn that is not only cards. A card whose turn nobody knows stays, and it is not a person's message.
     *
     * @param  Collection<int, ThreadTurnMessage>  $messages  of one turn
     * @param  list<int>  $visited  the turns read so far
     * @return Collection<int, ThreadTurnMessage>
     */
    private static function decidingMessages(Thread $thread, Collection $messages, array &$visited): Collection
    {
        $own = $messages->reject(fn (ThreadTurnMessage $message): bool => ConnectionReadyTurn::isFor($message));

        if ($own->isNotEmpty()) {
            return $own;
        }

        $deciding = new Collection;

        foreach ($messages as $card) {
            $runId = $card->author_user_id === null ? null : ConnectionReadyTurn::askedByRunId($card, $thread);

            // A turn that was read already has had its say.
            if ($runId !== null && in_array($runId, $visited, true)) {
                continue;
            }

            $visited[] = (int) $runId;
            $earlier = self::decidingMessages($thread, self::messagesOf($runId), $visited);
            $deciding = $deciding->concat($earlier->isEmpty() ? [$card] : $earlier);
        }

        return $deciding->isEmpty() ? $messages : $deciding;
    }

    /** @return Collection<int, ThreadTurnMessage> */
    private static function messagesOf(?int $runId): Collection
    {
        return ThreadTurnMessage::query()->where('task_run_id', $runId)->where(fn ($query) => $query->whereNull('intent')->orWhereNotIn('intent', [RunnerRecovery::INTENT, WalkthroughTurn::SKIP_INTENT]))->get(['source', 'send_key', 'author_user_id'])->toBase();
    }

    public function isPerson(): bool
    {
        return $this->isPerson;
    }

    /** Whether a Sentry alert wrote everything in the turn that a person did not. */
    public function isSentryAlert(): bool
    {
        return $this->isSentryAlert;
    }

    /** @return list<int> */
    public function authorIds(): array
    {
        return $this->authorIds;
    }

    public function label(): string
    {
        return match (true) {
            $this->source === TurnSpeaker::SENTRY_SOURCE => 'a Sentry alert',
            $this->source === 'automation' => 'an automation',
            $this->source === 'github' => 'a request on GitHub',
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
