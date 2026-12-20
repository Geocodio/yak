<?php

namespace App\Services\Threads;

use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use Illuminate\Support\Str;

/**
 * Who started the thread's latest turn: a person typing, or something that started it on nobody's behalf.
 */
final class TurnOrigin
{
    private const array REVIEW_SOURCES = ['github', 'github_review', 'repository_research', 'preview_repair'];

    private const array NON_PERSON_SOURCES = ['sentry', 'automation', 'system', 'ci', 'ci-failure', 'flaky-test', 'stack', ...self::REVIEW_SOURCES];

    private function __construct(private readonly string $source, private readonly bool $hasPersonAuthor) {}

    public static function for(Thread $thread): self
    {
        $message = ThreadTurnMessage::query()
            ->whereIn('task_run_id', $thread->runs()->select('id'))
            ->latest('id')
            ->first(['source', 'author_user_id']);

        $source = $message->source ?? $thread->source->value;

        return new self($source, $message?->author_user_id !== null && ! in_array($source, PendingSteeringMessage::INTERNAL_SOURCES, true));
    }

    public function isPerson(): bool
    {
        return $this->hasPersonAuthor || ! in_array($this->source, self::NON_PERSON_SOURCES, true);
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
        $origin = self::for($thread);

        if ($origin->isPerson()) {
            return null;
        }

        $owner = $thread->creator ?? $thread->rootThread()->owner;

        return "Started by {$origin->label()}" . ($owner === null ? '' : ' · ' . Str::before($owner->name, ' ') . ' notified');
    }
}
