<?php

namespace App\DataTransferObjects;

use JsonException;

/**
 * What the broker of a runner server wrote about its host. Memory and pool sizes are bytes.
 */
final readonly class HostReading
{
    /** A runner chooses the numbers. Above this, sums leave the integers and JavaScript rounds them. */
    private const int MAX = 2 ** 53;

    public function __construct(
        public int $at,
        public int $memoryTotal,
        public int $memoryAvailable,
        public float $load1,
        public int $cpuThreads,
        public ?int $poolUsed,
        public ?int $poolTotal,
    ) {}

    /** Null when the text is not JSON, or a field is missing, of the wrong type or out of range. */
    public static function fromJson(string $json): ?self
    {
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($data)) {
            return null;
        }

        $at = $data['at'] ?? null;
        $memoryTotal = $data['memory_total'] ?? null;
        $memoryAvailable = $data['memory_available'] ?? null;
        $load1 = $data['load1'] ?? null;
        $cpuThreads = $data['cpu_threads'] ?? null;
        $poolUsed = $data['pool_used'] ?? null;
        $poolTotal = $data['pool_total'] ?? null;

        if (! is_int($at) || ! is_int($memoryTotal) || ! is_int($memoryAvailable) || ! is_int($cpuThreads)
            || (! is_int($load1) && ! is_float($load1))
            || ($poolUsed !== null && ! is_int($poolUsed))
            || ($poolTotal !== null && ! is_int($poolTotal))) {
            return null;
        }

        foreach ([$at, $memoryTotal, $memoryAvailable, $load1, $cpuThreads, $poolUsed, $poolTotal] as $number) {
            if ($number !== null && ($number < 0 || $number > self::MAX)) {
                return null;
            }
        }

        return new self($at, $memoryTotal, $memoryAvailable, (float) $load1, $cpuThreads, $poolUsed, $poolTotal);
    }

    public function poolUsedPercent(): ?float
    {
        if ($this->poolUsed === null || $this->poolTotal === null || $this->poolTotal <= 0) {
            return null;
        }

        return $this->poolUsed / $this->poolTotal * 100;
    }
}
