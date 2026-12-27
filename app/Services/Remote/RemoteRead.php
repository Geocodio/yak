<?php

namespace App\Services\Remote;

use App\Jobs\RefreshRemoteReadJob;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Laravel\SerializableClosure\SerializableClosure;

/**
 * Data that lives on an outside service, read without waiting for it. A request gets what is cached at
 * once; a queued {@see RefreshRemoteReadJob} runs the fetcher and tells the audience when it is done.
 * Nothing calls the fetcher inline.
 *
 * @phpstan-type FetchedData array{state: 'loading'|'ready'|'refreshing'|'unreachable', data: mixed, updatedAt: ?string, error: ?string}
 * @phpstan-type Entry array{data: mixed, fetchedAt: ?string, failedAt: ?string, error: ?string, isDue?: bool}
 */
final class RemoteRead
{
    public const TTL_SECONDS = 86400;

    public const REFRESHING_HINT_SECONDS = 30;

    public const RETRY_SECONDS = 60;

    public const REFRESH_LOCK_SECONDS = 120;

    /**
     * @param  Closure(): mixed  $fetch  Runs in a queued job: declare it `static fn` (it must not capture `$this`) and return JSON-friendly data.
     * @return FetchedData
     */
    public static function read(string $key, int $freshSeconds, Closure $fetch, RemoteAudience $audience): array
    {
        $entry = self::entry($key);

        if ($entry === null) {
            self::queueRefresh($key, $fetch, $audience);

            return ['state' => 'loading', 'data' => null, 'updatedAt' => null, 'error' => null];
        }

        $fetchedAt = $entry['fetchedAt'] === null ? null : Carbon::parse($entry['fetchedAt']);
        $failedAt = $entry['failedAt'] === null ? null : Carbon::parse($entry['failedAt']);
        $isDue = $entry['isDue'] ?? false;

        if ($failedAt !== null && ($isDue || $fetchedAt === null || $failedAt->greaterThan($fetchedAt))) {
            if ($failedAt->diffInSeconds(now(), true) >= self::RETRY_SECONDS) {
                self::queueRefresh($key, $fetch, $audience);
            }

            return ['state' => 'unreachable', 'data' => $entry['data'], 'updatedAt' => $fetchedAt?->toIso8601String(), 'error' => $entry['error']];
        }

        $age = $isDue || $fetchedAt === null ? PHP_INT_MAX : $fetchedAt->diffInSeconds(now(), true);

        if ($age >= $freshSeconds) {
            self::queueRefresh($key, $fetch, $audience);
        }

        return [
            'state' => $age >= $freshSeconds && $age > self::REFRESHING_HINT_SECONDS ? 'refreshing' : 'ready',
            'data' => $entry['data'],
            'updatedAt' => $fetchedAt?->toIso8601String(),
            'error' => null,
        ];
    }

    /**
     * What is cached, without queueing a refresh: for a caller that is itself a job and fetches on a miss. Null when
     * nothing usable is cached (never read, stale, or the last failure is older than the retry wait). A recent
     * failure answers `unreachable`, so the caller does not hit the service again at once.
     *
     * @return FetchedData|null
     */
    public static function peek(string $key, int $freshSeconds): ?array
    {
        $entry = self::entry($key);

        if ($entry === null) {
            return null;
        }

        $fetchedAt = $entry['fetchedAt'] === null ? null : Carbon::parse($entry['fetchedAt']);
        $failedAt = $entry['failedAt'] === null ? null : Carbon::parse($entry['failedAt']);
        $isDue = $entry['isDue'] ?? false;

        if ($failedAt !== null && ($isDue || $fetchedAt === null || $failedAt->greaterThan($fetchedAt))) {
            return $failedAt->diffInSeconds(now(), true) >= self::RETRY_SECONDS
                ? null
                : ['state' => 'unreachable', 'data' => $entry['data'], 'updatedAt' => $fetchedAt?->toIso8601String(), 'error' => $entry['error']];
        }

        if ($isDue || $fetchedAt === null || $fetchedAt->diffInSeconds(now(), true) >= $freshSeconds) {
            return null;
        }

        return ['state' => 'ready', 'data' => $entry['data'], 'updatedAt' => $fetchedAt->toIso8601String(), 'error' => null];
    }

    /**
     * The last good data however old it is, without queueing anything; null when nothing was ever read.
     */
    public static function lastGood(string $key): mixed
    {
        return self::entry($key)['data'] ?? null;
    }

    /**
     * Stores data a job already has, as a fresh successful read.
     */
    public static function put(string $key, mixed $data): void
    {
        self::store($key, ['data' => $data, 'fetchedAt' => now()->toIso8601String(), 'failedAt' => null, 'error' => null]);
    }

    /**
     * Marks the cached data as due for a refresh and keeps it on screen, with the time it was read. The next read queues the fetcher
     * and answers `refreshing`; a failed last attempt stays failed until the refresh succeeds.
     */
    public static function invalidate(string $key): void
    {
        $entry = self::entry($key);

        if ($entry !== null) {
            self::store($key, [...$entry, 'failedAt' => null, 'error' => null, 'isDue' => true]);
        }

        Cache::forget(self::refreshingKey($key));
    }

    /**
     * Makes the next read fetch again after an `unreachable` answer (a person pressed Retry). The last good data
     * stays on screen while the fetch runs; with none, the next read starts from `loading`.
     *
     * @param  FetchedData  $fetched  the unreachable answer the person saw
     */
    public static function retry(string $key, array $fetched): void
    {
        if ($fetched['data'] === null) {
            self::forget($key);
            self::clearRefreshing($key);

            return;
        }

        self::invalidate($key);
    }

    public static function forget(string $key): void
    {
        Cache::forget(self::cacheKey($key));
    }

    /**
     * Keeps the last good data and records that the latest attempt failed.
     */
    public static function putFailure(string $key, string $error): void
    {
        $entry = self::entry($key) ?? ['data' => null, 'fetchedAt' => null, 'failedAt' => null, 'error' => null];

        self::store($key, [...$entry, 'failedAt' => now()->toIso8601String(), 'error' => $error]);
    }

    /**
     * Records that a job outside {@see read()} refreshes the key, so {@see whileRefreshing()} keeps answering with the last
     * data. Its own key: the lock {@see read()} takes before queueing its fetcher stays free.
     */
    public static function markRefreshing(string $key): void
    {
        Cache::put(self::markedRefreshKey($key), true, self::REFRESH_LOCK_SECONDS);
    }

    /**
     * Ends what {@see markRefreshing()} recorded, once the job read the key again or gave up.
     */
    public static function clearMarkedRefresh(string $key): void
    {
        Cache::forget(self::markedRefreshKey($key));
    }

    /**
     * The last good data however old it is, while a refresh of it is queued; null when none is queued, nothing was ever
     * read, or the last attempt failed.
     */
    public static function whileRefreshing(string $key): mixed
    {
        $entry = self::entry($key);

        if ($entry === null || $entry['fetchedAt'] === null || ! Cache::has(self::markedRefreshKey($key))) {
            return null;
        }

        return $entry['failedAt'] !== null && Carbon::parse($entry['failedAt'])->greaterThan(Carbon::parse($entry['fetchedAt'])) ? null : $entry['data'];
    }

    public static function clearRefreshing(string $key): void
    {
        Cache::forget(self::refreshingKey($key));
    }

    /**
     * @return Entry|null
     */
    private static function entry(string $key): ?array
    {
        /** @var Entry|null $entry */
        $entry = Cache::get(self::cacheKey($key));

        return $entry;
    }

    /**
     * @param  Entry  $entry
     */
    private static function store(string $key, array $entry): void
    {
        Cache::put(self::cacheKey($key), $entry, self::TTL_SECONDS);
    }

    private static function queueRefresh(string $key, Closure $fetch, RemoteAudience $audience): void
    {
        if (! Cache::add(self::refreshingKey($key), true, self::REFRESH_LOCK_SECONDS)) {
            return;
        }

        RefreshRemoteReadJob::dispatch($key, new SerializableClosure($fetch), $audience);
    }

    private static function cacheKey(string $key): string
    {
        return "remote-read:{$key}";
    }

    private static function refreshingKey(string $key): string
    {
        return "remote-read:refreshing:{$key}";
    }

    private static function markedRefreshKey(string $key): string
    {
        return "remote-read:marked-refresh:{$key}";
    }
}
