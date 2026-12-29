<?php

namespace App\Services\Threads;

use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use Throwable;

/**
 * Reads a sandbox's memory state from inside its container: whether the kernel killed something for
 * running over the container limit, and which processes hold the memory.
 *
 * @phpstan-type TopProcess array{command: string, count: int, rssBytes: int}
 * @phpstan-type Snapshot array{limitBytes: int, usedBytes: ?int, top: list<TopProcess>}
 */
class SandboxMemory
{
    private const TOP_PROCESSES = 4;

    /** The caller holds the thread row lock, so a sandbox that does not answer must not keep it for the default of ten minutes. */
    private const READ_TIMEOUT_SECONDS = 15;

    public function __construct(private readonly SandboxManager $sandboxes) {}

    /**
     * The memory state when the kernel killed a process since the last look, null when it did not or
     * when the container cannot be read. The thread's kill counter is updated; the caller saves the thread.
     *
     * @return Snapshot|null
     */
    public function newOutOfMemoryKill(Thread $thread): ?array
    {
        try {
            $result = $this->sandboxes->exec($thread, ['sh', '-c', 'cat /sys/fs/cgroup/memory.events; echo ---; cat /sys/fs/cgroup/memory.max; echo ---; cat /sys/fs/cgroup/memory.current; echo ---; ps -eo rss=,comm='], timeout: self::READ_TIMEOUT_SECONDS);
        } catch (Throwable) {
            return null;
        }

        if ($result->failed()) {
            return null;
        }

        [$events, $limit, $current, $processes] = array_pad(explode("---\n", $result->output()), 4, '');

        if (! preg_match('/^oom_kill\s+(\d+)/m', $events, $kills)) {
            return null;
        }

        $seen = (int) $thread->sandbox_oom_kills_seen;
        $thread->forceFill(['sandbox_oom_kills_seen' => (int) $kills[1]]);

        if ((int) $kills[1] <= $seen) {
            return null;
        }

        $limitBytes = ctype_digit(trim($limit)) ? (int) trim($limit) : 0;

        return [
            'limitBytes' => $limitBytes > 0 ? $limitBytes : self::bytes((string) config('yak.sandbox.memory_limit')),
            'usedBytes' => ctype_digit(trim($current)) ? (int) trim($current) : null,
            'top' => self::topProcesses($processes),
        ];
    }

    /**
     * Keeps the runner's memory_pressure report on the run so the conversation can show it.
     *
     * @param  array<string, mixed>  $line
     */
    public function recordWarning(TaskRun $run, array $line): void
    {
        $top = [];

        foreach (is_array($line['top'] ?? null) ? $line['top'] : [] as $process) {
            if (is_array($process) && is_string($process['command'] ?? null) && is_numeric($process['count'] ?? null) && is_numeric($process['rssBytes'] ?? null)) {
                $top[] = ['command' => $process['command'], 'count' => (int) $process['count'], 'rssBytes' => (int) $process['rssBytes']];
            }
        }

        $events = $run->oom_events ?? [];
        $events[] = [
            'at' => now()->toDateTimeString(),
            'limitBytes' => (int) ($line['limitBytes'] ?? 0),
            'usedBytes' => is_numeric($line['usedBytes'] ?? null) ? (int) $line['usedBytes'] : null,
            'action' => 'warned',
            'raisedLimit' => null,
            'top' => $top,
        ];

        $run->forceFill(['oom_events' => $events])->save();
    }

    /**
     * Resets the kill counter after the container restarted, which starts its counters from zero.
     */
    public function containerRestarted(Thread $thread): void
    {
        $thread->forceFill(['sandbox_oom_kills_seen' => 0]);
    }

    /**
     * Whether the host has memory for a container with the given limit.
     */
    public function hostHasRoomFor(string $limit): bool
    {
        return $this->sandboxes->availableMemoryBytes() >= self::bytes($limit);
    }

    /**
     * @return list<TopProcess>
     */
    private static function topProcesses(string $psOutput): array
    {
        $groups = [];

        foreach (preg_split('/\R/', trim($psOutput)) ?: [] as $line) {
            if (! preg_match('/^\s*(\d+)\s+(\S+)/', $line, $match)) {
                continue;
            }

            $groups[$match[2]]['count'] = ($groups[$match[2]]['count'] ?? 0) + 1;
            $groups[$match[2]]['rssBytes'] = ($groups[$match[2]]['rssBytes'] ?? 0) + (int) $match[1] * 1024;
        }

        uasort($groups, fn (array $a, array $b): int => $b['rssBytes'] <=> $a['rssBytes']);

        $top = [];

        foreach (array_slice($groups, 0, self::TOP_PROCESSES, true) as $command => $group) {
            $top[] = ['command' => (string) $command, 'count' => $group['count'], 'rssBytes' => $group['rssBytes']];
        }

        return $top;
    }

    /**
     * "node ×81 6.6 GB, php ×12 0.7 GB".
     *
     * @param  list<TopProcess>  $top
     */
    public static function describeTop(array $top, string $separator = ', '): string
    {
        return implode($separator, array_map(fn (array $process): string => "{$process['command']} ×{$process['count']} " . self::gigabytes($process['rssBytes']), $top));
    }

    public static function gigabytes(int $bytes): string
    {
        if ($bytes < 100 * 1024 ** 2) {
            return max(1, (int) round($bytes / 1024 ** 2)) . ' MB';
        }

        return rtrim(rtrim(number_format($bytes / 1024 ** 3, 1), '0'), '.') . ' GB';
    }

    /**
     * Bytes of a limit such as `8GB`.
     */
    public static function bytes(string $limit): int
    {
        if (! preg_match('/^(\d+(?:\.\d+)?)\s*([KMGT]?)i?B?$/i', trim($limit), $match)) {
            return 0;
        }

        return (int) ((float) $match[1] * 1024 ** (int) array_search(strtoupper($match[2]), ['', 'K', 'M', 'G', 'T'], true));
    }
}
