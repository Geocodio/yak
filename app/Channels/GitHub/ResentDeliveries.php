<?php

namespace App\Channels\GitHub;

use Illuminate\Support\Facades\Cache;

/**
 * Remembers which webhook deliveries Yak asked GitHub to send again, by the delivery's GUID, which every attempt of
 * one event shares. The webhook controller reads it to tell a late event from a current one.
 */
class ResentDeliveries
{
    public const int MAX_REQUESTS = 3;

    /** Minutes to wait after each request before the next one, so the last request outlives a long outage. */
    private const array WAIT_MINUTES = [1 => 5, 2 => 30, 3 => 30];

    /** GitHub resends a delivery for 3 days. */
    private const int KEPT_DAYS = 4;

    public function wasRequested(string $guid): bool
    {
        return $guid !== '' && $this->state($guid)['requests'] > 0;
    }

    /** Ends the requests for a delivery: it arrived, or Yak gives up on it. */
    public function settle(string $guid): void
    {
        $this->store($guid, [...$this->state($guid), 'isSettled' => true]);
    }

    /** Whether the delivery is still missing and its last request had time to arrive. */
    public function isDue(string $guid): bool
    {
        $state = $this->state($guid);

        return ! $state['isSettled'] && $state['waitUntil'] <= now()->getTimestamp();
    }

    public function isOutOfRequests(string $guid): bool
    {
        return $this->state($guid)['requests'] >= self::MAX_REQUESTS;
    }

    public function recordRequest(string $guid): void
    {
        $requests = $this->state($guid)['requests'] + 1;

        $this->store($guid, [
            'requests' => $requests,
            'waitUntil' => now()->addMinutes(self::WAIT_MINUTES[$requests] ?? 30)->getTimestamp(),
            'isSettled' => false,
        ]);
    }

    /**
     * @return array{requests: int, waitUntil: int, isSettled: bool}
     */
    private function state(string $guid): array
    {
        return Cache::get($this->key($guid)) ?? ['requests' => 0, 'waitUntil' => 0, 'isSettled' => false];
    }

    /**
     * @param  array{requests: int, waitUntil: int, isSettled: bool}  $state
     */
    private function store(string $guid, array $state): void
    {
        Cache::put($this->key($guid), $state, now()->addDays(self::KEPT_DAYS));
    }

    private function key(string $guid): string
    {
        return "github-webhook-resent:{$guid}";
    }
}
