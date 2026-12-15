<?php

namespace App\Mcp;

use App\Enums\ToolSource;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadActions;
use Closure;

/**
 * Leaves the action line on the target thread's timeline for a tool call, with where the call came from: the calling
 * thread, or Claude Code on the person's computer. A thread acting on itself leaves no `via`. The stored `via` names a calling thread by its internal id only; `ActionVia` names it for each reader.
 */
final class ToolAttribution
{
    /** @var array{threadId: int, via: array{source: string, threadId?: int}|null}|null */
    private static ?array $scoped = null;

    /**
     * @param  array{forUser?: ?User, forName?: ?string, text?: ?string}  $extra
     */
    /**
     * The action the service records for the work inside `$work` carries the same `via`, for services that leave their own
     * action line, such as starting a plan or stopping a turn.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    public static function around(ToolCaller $caller, Thread $target, Closure $work): mixed
    {
        $previous = self::$scoped;
        self::$scoped = ['threadId' => $target->id, 'via' => self::viaFor($caller, $target)];

        try {
            return $work();
        } finally {
            self::$scoped = $previous;
        }
    }

    /**
     * @return array{source: string, threadId?: int}|null
     */
    public static function scopedVia(Thread $thread): ?array
    {
        return self::$scoped !== null && self::$scoped['threadId'] === $thread->id ? self::$scoped['via'] : null;
    }

    /**
     * @param  array{forUser?: ?User, forName?: ?string, text?: ?string}  $extra
     */
    public static function record(ToolCaller $caller, Thread $target, string $kind, array $extra = []): void
    {
        $via = self::viaFor($caller, $target);

        app(ThreadActions::class)->record($target, $kind, $caller->person, $via === null ? $extra : [...$extra, 'via' => $via]);
    }

    /**
     * @return array{source: string, threadId?: int}|null
     */
    private static function viaFor(ToolCaller $caller, Thread $target): ?array
    {
        return match (true) {
            $caller->source === ToolSource::Device => ['source' => 'device'],
            $caller->thread !== null && ! $caller->thread->is($target) => ['source' => 'thread', 'threadId' => $caller->thread->id],
            default => null,
        };
    }
}
