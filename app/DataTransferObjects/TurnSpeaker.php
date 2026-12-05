<?php

namespace App\DataTransferObjects;

use App\Models\User;
use App\Models\YakTask;

/**
 * Who Claude is told is speaking in the prompt of a turn. A Yak user is verified; a name from outside Yak (a Slack
 * or Linear person, a GitHub reviewer, someone who answered under a plain name) is carried with its source and
 * marked as unverified; text Yak wrote itself has nobody.
 */
final readonly class TurnSpeaker
{
    /** Sources whose text comes from a person outside Yak. */
    private const array OUTSIDE_SOURCES = ['slack', 'linear', 'github', 'github_review', 'email'];

    private function __construct(
        public ?User $user,
        public ?string $name,
        public ?string $source,
    ) {}

    public static function person(User $user): self
    {
        return new self($user, $user->name, 'thread');
    }

    public static function outside(?string $name, string $source): self
    {
        return new self(null, $name === null || trim($name) === '' ? null : $name, $source);
    }

    public static function nobody(): self
    {
        return new self(null, null, null);
    }

    public function isNobody(): bool
    {
        return $this->user === null && $this->source === null;
    }

    /**
     * The task's own author when a Yak user wrote it; else the outside name or source it came from; else the person
     * who started it in Yak. Yak's own text (system, CI) has nobody.
     */
    public static function forTask(YakTask $task): self
    {
        if (in_array($task->source, ['system', 'ci'], true)) {
            return self::nobody();
        }

        $author = $task->author_user_id === null ? null : User::query()->whereKey($task->author_user_id)->first();

        if ($author !== null) {
            return self::person($author);
        }

        if (filled($task->author_name) || in_array($task->source, self::OUTSIDE_SOURCES, true)) {
            return self::outside($task->author_name, (string) $task->source);
        }

        $starter = $task->started_by_user_id === null ? null : User::query()->whereKey($task->started_by_user_id)->first();

        return $starter === null ? self::nobody() : self::person($starter);
    }

    /**
     * The person who answered the round of questions that resumes the turn.
     *
     * @param  array<string, mixed>  $round
     */
    public static function forAnsweredRound(array $round): self
    {
        $answerer = ($round['answered_by_user_id'] ?? null) === null ? null : User::query()->whereKey($round['answered_by_user_id'])->first();

        return $answerer === null ? self::outside(is_string($round['answered_by'] ?? null) ? $round['answered_by'] : null, 'thread') : self::person($answerer);
    }
}
