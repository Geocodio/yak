<?php

namespace App\Mcp;

use App\Mcp\Tools\YakTool;
use App\Models\Thread;
use App\Services\Threads\PublicRepos\PublicRepoToolRouter;

/**
 * The list of Yak tool classes, the one place a thread's runner and the local endpoint both read.
 */
class YakToolCatalog
{
    /** @var list<class-string<YakTool>>|null */
    private static ?array $fake = null;

    /**
     * Replaces the list; for tests. `fake(null)` restores it.
     *
     * @param  list<class-string<YakTool>>|null  $tools
     */
    public static function fake(?array $tools): void
    {
        self::$fake = $tools;
    }

    /**
     * @return list<class-string<YakTool>>
     */
    public static function all(): array
    {
        return self::$fake ?? [];
    }

    public static function find(string $name): ?YakTool
    {
        foreach (self::all() as $class) {
            $tool = app($class);

            if ($tool->name() === $name) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>, alwaysLoad: bool}>
     */
    public static function forThread(Thread $thread): array
    {
        $isLimited = $thread->hasPublicRepoLimits();
        $listing = [];

        foreach (self::all() as $class) {
            $tool = app($class);

            if ($tool->hiddenIn($thread) || ($isLimited && in_array($tool->name(), PublicRepoToolRouter::HIDDEN_TOOLS, true))) {
                continue;
            }

            $definition = $tool->toArray();
            $listing[] = [
                'name' => $definition['name'],
                'description' => $definition['description'] ?? '',
                'inputSchema' => $definition['inputSchema'] ?? [],
                'alwaysLoad' => $tool->loadedAtStart(),
            ];
        }

        return $listing;
    }
}
