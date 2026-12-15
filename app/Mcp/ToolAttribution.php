<?php

namespace App\Mcp;

use App\Enums\ToolSource;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadActions;

/**
 * Leaves the action line on the target thread's timeline for a tool call, with where the call came from: the calling
 * thread, or Claude Code on the person's computer. A thread acting on itself leaves no `via`. The stored `via` names a calling thread by its internal id only; `ActionVia` names it for each reader.
 */
final class ToolAttribution
{
    /**
     * @param  array{forUser?: ?User, forName?: ?string, text?: ?string}  $extra
     */
    public static function record(ToolCaller $caller, Thread $target, string $kind, array $extra = []): void
    {
        $via = match (true) {
            $caller->source === ToolSource::Device => ['source' => 'device'],
            $caller->thread !== null && ! $caller->thread->is($target) => ['source' => 'thread', 'threadId' => $caller->thread->id],
            default => null,
        };

        app(ThreadActions::class)->record($target, $kind, $caller->person, $via === null ? $extra : [...$extra, 'via' => $via]);
    }
}
