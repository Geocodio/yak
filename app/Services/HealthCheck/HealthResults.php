<?php

namespace App\Services\HealthCheck;

use App\DataTransferObjects\HealthResultData;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Cache;

/**
 * Health check results as the pages read them. A check that only looks at this process answers inline from
 * a cache of {@see self::FRESH_SECONDS}; every other check runs in a queued job behind
 * {@see RemoteRead}, so no request waits on an outside API or a slow local command.
 *
 * @phpstan-import-type HealthResultShape from HealthResultData
 */
final class HealthResults
{
    public const FRESH_SECONDS = 60;

    /**
     * @param  list<string>  $ids
     * @return array<string, array{state: 'loading'|'ready'|'refreshing'|'unreachable', data: HealthResultShape|null, updatedAt: ?string, error: ?string}>
     */
    public static function for(array $ids, RemoteAudience $audience): array
    {
        $results = [];

        foreach ($ids as $id) {
            $results[$id] = self::one($id, $audience);
        }

        return $results;
    }

    /**
     * @return array{state: 'loading'|'ready'|'refreshing'|'unreachable', data: HealthResultShape|null, updatedAt: ?string, error: ?string}
     */
    public static function one(string $id, RemoteAudience $audience): array
    {
        if (Registry::runsInRequest($id)) {
            /** @var HealthResultShape $data */
            $data = Cache::remember(self::cacheKey($id), self::FRESH_SECONDS, fn (): array => self::run($id));

            return ['state' => 'ready', 'data' => $data, 'updatedAt' => now()->toIso8601String(), 'error' => null];
        }

        return RemoteRead::read(self::cacheKey($id), self::FRESH_SECONDS, static fn (): array => self::run($id), $audience);
    }

    /**
     * Makes the next read run the check again; a result already shown stays on screen until it lands.
     */
    public static function refresh(string $id): void
    {
        Registry::runsInRequest($id) ? Cache::forget(self::cacheKey($id)) : RemoteRead::invalidate(self::cacheKey($id));
    }

    /**
     * @return HealthResultShape
     */
    private static function run(string $id): array
    {
        return HealthResultData::from(app(Registry::class)->get($id)->run())->toArray();
    }

    private static function cacheKey(string $id): string
    {
        return "health:check:{$id}";
    }
}
