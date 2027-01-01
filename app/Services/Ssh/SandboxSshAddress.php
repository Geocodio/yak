<?php

namespace App\Services\Ssh;

use App\Models\ReviewCopy;
use App\Models\Thread;
use OutOfRangeException;

/**
 * The loopback address the wake daemon listens on for a sandbox. Derived from the id, so there is no column and no
 * registry: 127.<16 + id >> 16>.<id >> 8 & 255>.<id & 255> for a thread. The running copies of a review have the 64
 * networks after those of the threads, from 127.80 on, so an address never means both.
 */
final class SandboxSshAddress
{
    /** The highest id of a thread, and of a running copy, that has an address. */
    public const MAX_THREAD_ID = 4_194_303;

    private const int THREADS_FROM = 16;

    private const int COPIES_FROM = 80;

    public static function for(Thread|ReviewCopy $target): string
    {
        $id = (int) $target->id;

        if ($id < 1 || $id > self::MAX_THREAD_ID) {
            throw new OutOfRangeException(($target instanceof Thread ? 'Thread' : 'Review copy') . " id {$id} has no sandbox ssh address.");
        }

        return sprintf('127.%d.%d.%d', ($target instanceof Thread ? self::THREADS_FROM : self::COPIES_FROM) + ($id >> 16), ($id >> 8) & 255, $id & 255);
    }

    public static function threadFor(string $address): ?Thread
    {
        $id = self::idFrom($address, self::THREADS_FROM);

        return $id === null ? null : Thread::withoutGlobalScopes()->find($id);
    }

    public static function copyFor(string $address): ?ReviewCopy
    {
        $id = self::idFrom($address, self::COPIES_FROM);

        return $id === null ? null : ReviewCopy::findAnyones($id);
    }

    private static function idFrom(string $address, int $firstNetwork): ?int
    {
        if (preg_match('/^127\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/', $address, $parts) !== 1) {
            return null;
        }

        [, $high, $middle, $low] = array_map('intval', $parts);

        if ($high < $firstNetwork || $high >= $firstNetwork + 64 || $middle > 255 || $low > 255) {
            return null;
        }

        $id = (($high - $firstNetwork) << 16) | ($middle << 8) | $low;

        return $id < 1 ? null : $id;
    }
}
