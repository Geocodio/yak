<?php

namespace App\Mcp;

use App\Models\Thread;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\Secrets\ThreadSecrets;
use Illuminate\Support\Facades\Gate;

/**
 * Finds the thread a tool names and runs the checks the dashboard runs. An unknown thread and one the person may not
 * see give the same sentence, so a reference never confirms that a private thread exists.
 */
class ThreadTarget
{
    public const string NOT_FOUND = 'There is no thread with that id that you may read.';

    public static function find(mixed $reference): ?Thread
    {
        return is_string($reference) ? Thread::query()->withoutGlobalScopes()->where('public_id', $reference)->first() : null;
    }

    /**
     * @throws ToolRefused
     */
    public static function view(ToolCaller $caller, string $reference): Thread
    {
        $target = self::find($reference);

        if ($target === null || ($caller->person === null ? ! ThreadReadAccess::mayRead(null, $caller->thread, $target) : ! Gate::forUser($caller->person)->allows('view', $target))) {
            throw new ToolRefused(self::NOT_FOUND);
        }

        return $target;
    }

    /**
     * A thread whose text may go into the calling thread.
     *
     * @throws ToolRefused
     */
    public static function read(ToolCaller $caller, string $reference): Thread
    {
        $target = self::find($reference);

        if ($target === null || ! ThreadReadAccess::mayRead($caller->person, $caller->thread, $target)) {
            throw new ToolRefused(self::NOT_FOUND);
        }

        if ($caller->thread !== null && ! app(ConnectionSensitivity::class)->carryInto($caller->thread, $target, $caller->person, $caller->thread->runs()->max('id'))) {
            throw new ToolRefused(self::NOT_FOUND);
        }

        return $target;
    }

    /**
     * A thread the person may steer.
     *
     * @throws ToolRefused
     */
    public static function drive(ToolCaller $caller, string $reference): Thread
    {
        $person = $caller->requirePerson();
        $target = self::view($caller, $reference);

        if (! Gate::forUser($person)->allows('drive', $target)) {
            throw new ToolRefused('You may not steer that thread. Ask somebody who has access to it to do this.');
        }

        return $target;
    }

    /**
     * Text of the calling thread goes into `$target`: the sensitive connections the caller read bind the target first, and
     * a key that the target does not know stays out.
     *
     * @throws ToolRefused
     */
    public static function carryFromCaller(ToolCaller $caller, Thread $target, string $text = ''): void
    {
        if ($caller->thread !== null && app(ThreadSecrets::class)->bringsUnknownKey($text, $caller->thread, $target)) {
            throw new ToolRefused('The text holds a key that a person shared with this thread, and the other thread may not have it. Take the key out.');
        }

        if ($caller->thread !== null && ! $caller->thread->is($target) && ! app(ConnectionSensitivity::class)->carryInto($target, $caller->thread, $caller->person, $caller->thread->runs()->max('id'))) {
            throw new ToolRefused('This thread read a sensitive connection, so its text may not go into that thread. Ask a person to do this from the thread page.');
        }
    }
}
