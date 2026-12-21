<?php

namespace App\DataTransferObjects;

use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\TurnOrigin;

/**
 * Who Claude is told is speaking in the prompt of a turn. A Yak user is verified; a name from outside Yak (a Slack
 * or Linear person, a GitHub reviewer, someone who answered under a plain name) is carried with its source and
 * marked as unverified; text Yak wrote itself has nobody.
 */
final readonly class TurnSpeaker
{
    /** Sources whose text comes from a person outside Yak. */
    public const array OUTSIDE_SOURCES = ['slack', 'linear', 'github', 'github_review', 'email'];

    /** Sources whose text Yak writes itself and that carry no person at all. */
    private const array NOBODY_SOURCES = PendingSteeringMessage::YAK_SOURCES;

    /** Sources whose text Yak writes itself: they never carry a name from outside Yak. */
    private const array YAK_SOURCES = ['system', 'ci', 'sentry', 'cli', 'ci-failure', 'flaky-test', 'preview-repair', 'steering'];

    /** The other sources of text that a Yak user stands behind. One that is on no list is kept, so it never reads as typed. */
    private const array STANDS_BEHIND_SOURCES = [...TurnOrigin::PERSON_SOURCES, ...self::YAK_SOURCES, PendingSteeringMessage::STACK_SOURCE, 'manual'];

    private function __construct(
        public ?User $user,
        public ?string $name,
        public ?string $source,
    ) {}

    /**
     * `$source` is where the text came from. Text that the person typed, or that Yak wrote for work they started, counts as
     * typed in Yak. The turn keeps every other source: a channel, an automation, Claude in another thread, or an unknown one.
     */
    public static function person(User $user, ?string $source = null): self
    {
        return new self($user, $user->name, $source === null || in_array($source, self::STANDS_BEHIND_SOURCES, true) ? 'thread' : $source);
    }

    public static function outside(?string $name, string $source): self
    {
        return new self(null, $name === null || trim($name) === '' ? null : $name, $source);
    }

    public static function nobody(): self
    {
        return new self(null, null, null);
    }

    /**
     * Text between the threads of a stack: it speaks for the person whose turn wrote it. Without one it keeps its
     * source, so the turn that reads it has no person either, and never counts as Yak's own text.
     */
    public static function betweenThreads(?User $person): self
    {
        return $person === null ? new self(null, null, PendingSteeringMessage::STACK_SOURCE) : self::person($person);
    }

    public function isNobody(): bool
    {
        return $this->user === null && in_array($this->source, [null, PendingSteeringMessage::STACK_SOURCE], true);
    }

    /**
     * The speaker, in this order: the task's author when a Yak user wrote it (verified); for a task from an outside
     * source, the name that source gave (unverified, or no name); the person who started it in Yak (verified); a bare
     * name with no user (unverified); else nobody. Yak's own text (system, CI) has nobody, a steering follow-up has
     * only its author, the task of a sub-thread has the author of its brief, and no other source Yak writes itself is
     * ever given an outside speaker.
     */
    public static function forTask(YakTask $task): self
    {
        if (in_array($task->source, self::NOBODY_SOURCES, true)) {
            return self::nobody();
        }

        $child = $task->source === YakTask::SOURCE_STACK ? Thread::query()->withoutGlobalScopes()->find($task->thread_id) : null;

        if ($child !== null) {
            return self::betweenThreads(ActiveRequester::ofSubThread($child));
        }

        $author = $task->author_user_id === null ? null : User::query()->whereKey($task->author_user_id)->first();

        if ($author !== null) {
            return self::person($author, $task->source);
        }

        // A steering follow-up carries the queued messages folded together: it speaks for their one linked sender
        // (its author) or for nobody, never for the thread's starter.
        if ($task->source === 'steering') {
            return self::nobody();
        }

        if (in_array($task->source, self::OUTSIDE_SOURCES, true)) {
            return self::outside($task->author_name, (string) $task->source);
        }

        $starter = $task->started_by_user_id === null ? null : User::query()->whereKey($task->started_by_user_id)->first();

        if ($starter !== null) {
            return self::person($starter, $task->source);
        }

        if (filled($task->author_name) && ! in_array($task->source, self::YAK_SOURCES, true)) {
            return self::outside($task->author_name, (string) $task->source);
        }

        return self::nobody();
    }

    /**
     * The speaker of a waiting request: its author when that is a Yak user (verified); else the stored name with the
     * row's source (unverified). Text Yak wrote itself has nobody, and text between threads only the person it is for.
     */
    public static function forRequest(PendingSteeringMessage $message): self
    {
        if ($message->isFromYak()) {
            return self::nobody();
        }

        $author = $message->author_user_id === null ? null : User::query()->whereKey($message->author_user_id)->first();

        return match (true) {
            $author !== null => self::person($author, $message->source),
            $message->isStackReport() => self::betweenThreads(null),
            default => self::outside($message->author_name, (string) ($message->source ?? 'thread')),
        };
    }

    /**
     * The person who answered the round of questions that resumes the turn.
     *
     * @param  array<string, mixed>  $round
     */
    public static function forAnsweredRound(array $round): self
    {
        $answerer = ($round['answered_by_user_id'] ?? null) === null ? null : User::query()->whereKey($round['answered_by_user_id'])->first();

        return $answerer === null ? self::outside(is_string($round['answered_by'] ?? null) ? $round['answered_by'] : null, is_string($round['answered_via'] ?? null) ? $round['answered_via'] : 'thread') : self::person($answerer, $round['answered_via'] ?? null);
    }
}
