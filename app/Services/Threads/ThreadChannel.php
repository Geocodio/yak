<?php

namespace App\Services\Threads;

use App\DataTransferObjects\SandboxReference;
use App\Models\Thread;

/**
 * The names of a broker channel and its keys. A channel of a runner server carries the server after an
 * at sign: `threads:5@runner-1`. Its keys carry the part before it: `threads:5:in@runner-1`. The main
 * server has no suffix.
 */
final class ThreadChannel
{
    public static function for(Thread $thread): string
    {
        return self::withServer('threads:' . $thread->id, $thread->sandboxServer());
    }

    public static function forRun(int $runId, string $server = SandboxReference::LOCAL): string
    {
        return self::withServer('runs:' . $runId, $server);
    }

    public static function threadId(string $channel): ?int
    {
        return preg_match('/^threads:(\d+)(?:@|$)/', $channel, $matches) === 1 ? (int) $matches[1] : null;
    }

    public static function server(string $channel): string
    {
        return str_contains($channel, '@') ? substr($channel, strpos($channel, '@') + 1) : SandboxReference::LOCAL;
    }

    /** The channel without its server: the member of the set `broker:channels@server`. */
    public static function plain(string $channel): string
    {
        return explode('@', $channel, 2)[0];
    }

    public static function key(string $channel, string $part): string
    {
        return self::withServer(self::plain($channel) . ':' . $part, self::server($channel));
    }

    public static function fromKey(string $key, string $part): string
    {
        $server = self::server($key);
        $plain = substr(self::plain($key), 0, -strlen(':' . $part));

        return self::withServer($plain, $server);
    }

    private static function withServer(string $name, string $server): string
    {
        return $server === SandboxReference::LOCAL ? $name : $name . '@' . $server;
    }
}
