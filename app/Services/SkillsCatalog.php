<?php

namespace App\Services;

use App\DataTransferObjects\BundledSkill;
use App\DataTransferObjects\InstalledPlugin;
use App\DataTransferObjects\Marketplace;
use App\DataTransferObjects\MarketplacePlugin;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;

/**
 * Everything the Skills page lists: what is installed, what ships with Yak, every marketplace plugin and
 * the marketplaces themselves. Reading it runs the `claude` command line tool, so the page gets it through
 * {@see RemoteRead} and never in a request.
 *
 * @phpstan-type InstalledRow array{key: string, name: string, marketplace: string, version: string, enabled: bool, installedAt: string, lastUpdatedAt: ?string}
 * @phpstan-type AvailableRow array{key: string, name: string, description: string, marketplace: string, category: ?string, link: ?string}
 * @phpstan-type CatalogData array{installed: list<InstalledRow>, bundled: list<array{name: string, description: string}>, available: list<AvailableRow>, marketplaces: list<array{name: string, source: string, lastUpdatedAt: ?string}>}
 */
class SkillsCatalog
{
    public const CACHE_KEY = 'skills:catalog';

    public const FRESH_SECONDS = 300;

    public function __construct(private readonly SkillManager $skills, private readonly MarketplaceReader $marketplaceReader) {}

    /**
     * @return array{state: 'loading'|'ready'|'refreshing'|'unreachable', data: CatalogData|null, updatedAt: ?string, error: ?string}
     */
    public static function fetched(int $userId): array
    {
        return RemoteRead::read(self::CACHE_KEY, self::FRESH_SECONDS, static fn (): array => app(self::class)->read(), RemoteAudience::forUser($userId, ['catalog']));
    }

    /**
     * Stores a fresh copy, for a job that just changed what is installed.
     */
    public static function refreshStored(): void
    {
        RemoteRead::put(self::CACHE_KEY, app(self::class)->read());
    }

    /**
     * @return CatalogData
     */
    public function read(): array
    {
        return [
            'installed' => array_values($this->skills->listInstalled()->map(fn (InstalledPlugin $plugin): array => [
                'key' => $plugin->key(),
                'name' => $plugin->name,
                'marketplace' => $plugin->marketplace,
                'version' => $plugin->version,
                'enabled' => $plugin->enabled,
                'installedAt' => $plugin->installedAt->toIso8601String(),
                'lastUpdatedAt' => $plugin->lastUpdated?->toIso8601String(),
            ])->all()),
            'bundled' => array_values($this->skills->listBundledSkills()->map(fn (BundledSkill $skill): array => ['name' => $skill->name, 'description' => $skill->description])->all()),
            'available' => array_values($this->marketplaceReader->listAll()->map(fn (MarketplacePlugin $plugin): array => [
                'key' => $plugin->key(),
                'name' => $plugin->name,
                'description' => $plugin->description,
                'marketplace' => $plugin->marketplace,
                'category' => $plugin->category,
                'link' => $plugin->link(),
            ])->all()),
            'marketplaces' => array_values($this->skills->listMarketplaces()->map(fn (Marketplace $marketplace): array => [
                'name' => $marketplace->name,
                'source' => $marketplace->source,
                'lastUpdatedAt' => $marketplace->lastUpdated?->toIso8601String(),
            ])->all()),
        ];
    }
}
