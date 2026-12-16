<?php

namespace App\Http\Controllers;

use App\Http\Requests\Skills\InstallSkillRequest;
use App\Jobs\Settings\RunSkillActionJob;
use App\Models\ActionRun;
use App\Services\Remote\ActionRuns;
use App\Services\SkillsCatalog;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings, Skills. The list comes from {@see SkillsCatalog} through a cached read; every change runs the
 * `claude` command line tool in a queued job and shows on the page as a run.
 *
 * @phpstan-import-type AvailableRow from SkillsCatalog
 * @phpstan-import-type InstalledRow from SkillsCatalog
 */
class SkillController extends Controller
{
    private const AVAILABLE_PER_PAGE = 24;

    public function index(Request $request): Response
    {
        $user = $request->user() ?? abort(401);
        $search = $request->string('search')->toString();
        $filter = $request->string('filter', 'all')->toString();
        $category = $request->string('category')->toString();
        $page = max(1, $request->integer('page', 1));

        $fetched = SkillsCatalog::fetched($user->id);

        if (is_array($fetched['data'])) {
            $catalog = $fetched['data'];
            $fetched['data'] = [
                'installed' => $this->installedData($catalog['installed'], $search),
                'bundled' => $this->bundledData($catalog['bundled'], $search),
                'available' => $this->availableData($catalog, $search, $category, $page),
                'categories' => $this->categoriesData($this->availableItems($catalog, $search)),
                'recommended' => $this->recommendedData($catalog, $search, $filter),
                'marketplaces' => $this->marketplacesData($catalog['marketplaces']),
            ];
        }

        return Inertia::render('Skills/Index', [
            'catalog' => $fetched,
            'filters' => [
                'search' => $search,
                'filter' => $filter,
                'category' => $category,
            ],
        ]);
    }

    public function store(InstallSkillRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        if (! empty($validated['url'])) {
            return $this->queue($request, 'install-url', ['url' => $validated['url']], 'url');
        }

        $name = (string) $validated['name'];
        $marketplace = $validated['marketplace'] ?? null;
        $marketplace = $marketplace !== '' ? $marketplace : null;

        return $this->queue($request, 'install', ['name' => $name, 'marketplace' => $marketplace], $marketplace === null ? $name : "{$name}@{$marketplace}");
    }

    public function update(Request $request, string $name): RedirectResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        return $this->queue($request, $validated['enabled'] ? 'enable' : 'disable', ['name' => $name], $name);
    }

    /**
     * Removing a skill whose install is still running cancels that install first.
     */
    public function destroy(Request $request, string $name): RedirectResponse
    {
        $user = $request->user() ?? abort(401);
        $installRun = ActionRuns::latest($user, RunSkillActionJob::runKind('install', $name));
        $isCancelling = $installRun !== null && $installRun->status === 'pending' && ! $installRun->isStale();

        if ($isCancelling) {
            $installRun->fail('Cancelled');
        }

        return $this->queue($request, 'uninstall', ['name' => $name], $name, isQuiet: $isCancelling);
    }

    public function upgrade(Request $request, string $name): RedirectResponse
    {
        return $this->queue($request, 'upgrade', ['name' => $name], $name);
    }

    /**
     * @param  array<string, string|null>  $parameters
     */
    private function queue(Request $request, string $action, array $parameters, ?string $name, bool $isQuiet = false): RedirectResponse
    {
        $user = $request->user() ?? abort(401);
        ActionRuns::startAndDispatch($user, RunSkillActionJob::runKind($action, $name), $user, fn (ActionRun $run) => RunSkillActionJob::dispatch($action, $parameters, $run->id, $isQuiet));

        return back();
    }

    /**
     * @param  list<InstalledRow>  $installed
     * @return list<array{key: string, name: string, marketplace: string, version: string, enabled: bool, installedAgo: string, lastUpdatedAgo: ?string}>
     */
    private function installedData(array $installed, string $search): array
    {
        return $this->filterBySearch(collect($installed), fn (array $plugin): string => $plugin['name'], $search)
            ->map(fn (array $plugin): array => [
                'key' => $plugin['key'],
                'name' => $plugin['name'],
                'marketplace' => $plugin['marketplace'],
                'version' => $plugin['version'] !== '' ? mb_substr($plugin['version'], 0, 7) : '',
                'enabled' => $plugin['enabled'],
                'installedAgo' => Carbon::parse($plugin['installedAt'])->diffForHumans(),
                'lastUpdatedAgo' => $plugin['lastUpdatedAt'] !== null ? Carbon::parse($plugin['lastUpdatedAt'])->diffForHumans() : null,
            ])
            ->values()
            ->pipe(fn (Collection $rows): array => array_values($rows->all()));
    }

    /**
     * @param  list<array{name: string, description: string}>  $bundled
     * @return list<array{name: string, description: string}>
     */
    private function bundledData(array $bundled, string $search): array
    {
        return $this->filterBySearch(collect($bundled), fn (array $skill): string => $skill['name'] . ' ' . $skill['description'], $search)->pipe(fn (Collection $rows): array => array_values($rows->all()));
    }

    /**
     * @param  array{installed: list<InstalledRow>, available: list<AvailableRow>}  $catalog
     * @return array{items: list<AvailableRow>, page: int, lastPage: int, total: int, perPage: int}
     */
    private function availableData(array $catalog, string $search, string $category, int $page): array
    {
        $items = $this->availableItems($catalog, $search)
            ->sort(function (array $a, array $b): int {
                $aCategory = $a['category'] !== null ? mb_strtolower($a['category']) : "\u{10FFFF}";
                $bCategory = $b['category'] !== null ? mb_strtolower($b['category']) : "\u{10FFFF}";

                return [$aCategory, mb_strtolower($a['name'])] <=> [$bCategory, mb_strtolower($b['name'])];
            })
            ->values();

        if ($category !== '') {
            $items = $items->filter(fn (array $plugin): bool => $this->categoryValue($plugin) === $category)->values();
        }

        $total = $items->count();
        $lastPage = max(1, (int) ceil($total / self::AVAILABLE_PER_PAGE));
        $page = max(1, min($page, $lastPage));

        return [
            'items' => array_values($items->slice(($page - 1) * self::AVAILABLE_PER_PAGE, self::AVAILABLE_PER_PAGE)->all()),
            'page' => $page,
            'lastPage' => $lastPage,
            'total' => $total,
            'perPage' => self::AVAILABLE_PER_PAGE,
        ];
    }

    /**
     * @param  Collection<int, AvailableRow>  $available
     * @return list<array{value: string, label: string, count: int}>
     */
    private function categoriesData(Collection $available): array
    {
        $counts = [];

        foreach ($available as $plugin) {
            $value = $this->categoryValue($plugin);
            $counts[$value] = ($counts[$value] ?? 0) + 1;
        }

        $otherCount = $counts['other'] ?? null;
        unset($counts['other']);

        $rows = [];

        foreach ($counts as $value => $count) {
            $rows[] = ['value' => (string) $value, 'label' => ucfirst((string) $value), 'count' => $count];
        }

        usort($rows, fn (array $a, array $b) => $b['count'] <=> $a['count'] ?: strcasecmp($a['label'], $b['label']));

        if ($otherCount !== null) {
            $rows[] = ['value' => 'other', 'label' => 'Other', 'count' => $otherCount];
        }

        return $rows;
    }

    /**
     * @param  array{installed: list<InstalledRow>, available: list<AvailableRow>}  $catalog
     * @return list<array<string, mixed>>
     */
    private function recommendedData(array $catalog, string $search, string $filter): array
    {
        if ($search !== '' || ! in_array($filter, ['all', 'available'], true)) {
            return [];
        }

        $installedNames = array_map(fn (array $plugin): string => $plugin['name'], $catalog['installed']);

        // The same plugin is often published in more than one marketplace, so
        // recommendations exclude and dedupe by name rather than by key.
        $available = collect($catalog['available'])
            ->reject(fn (array $plugin): bool => in_array($plugin['name'], $installedNames, true))
            ->unique('name')
            ->values();

        /** @var array<int, string> $popularNames */
        $popularNames = config('yak.recommended_plugins', []);
        $popular = $available
            ->filter(fn (array $plugin): bool => in_array($plugin['name'], $popularNames, true))
            ->sortBy(fn (array $plugin) => array_search($plugin['name'], $popularNames, true))
            ->values();
        $popularKeys = $popular->pluck('key')->all();
        $installedCategories = $this->installedCategories($catalog);

        $similar = $available
            ->reject(fn (array $plugin): bool => in_array($plugin['key'], $popularKeys, true))
            ->filter(fn (array $plugin): bool => $plugin['category'] !== null && in_array(mb_strtolower($plugin['category']), $installedCategories, true))
            ->sortBy(fn (array $plugin): string => mb_strtolower($plugin['name']))
            ->values();

        return $popular->map(fn (array $plugin): array => $plugin + ['recommendedReason' => 'popular'])
            ->concat($similar->map(fn (array $plugin): array => $plugin + ['recommendedReason' => 'similar']))
            ->unique('name')
            ->take(6)
            ->values()
            ->pipe(fn (Collection $rows): array => array_values($rows->all()));
    }

    /**
     * @param  array{installed: list<InstalledRow>, available: list<AvailableRow>}  $catalog
     * @return list<string>
     */
    private function installedCategories(array $catalog): array
    {
        $installedKeys = array_map(fn (array $plugin): string => $plugin['key'], $catalog['installed']);

        return collect($catalog['available'])
            ->filter(fn (array $plugin): bool => $plugin['category'] !== null && in_array($plugin['key'], $installedKeys, true))
            ->map(fn (array $plugin): string => mb_strtolower((string) $plugin['category']))
            ->unique()
            ->values()
            ->pipe(fn (Collection $rows): array => array_values($rows->all()));
    }

    /**
     * @param  list<array{name: string, source: string, lastUpdatedAt: ?string}>  $marketplaces
     * @return list<array{name: string, source: string, lastUpdatedAgo: ?string}>
     */
    private function marketplacesData(array $marketplaces): array
    {
        return array_map(fn (array $marketplace): array => [
            'name' => $marketplace['name'],
            'source' => $marketplace['source'],
            'lastUpdatedAgo' => $marketplace['lastUpdatedAt'] !== null ? Carbon::parse($marketplace['lastUpdatedAt'])->diffForHumans() : null,
        ], $marketplaces);
    }

    /**
     * @param  AvailableRow  $plugin
     */
    private function categoryValue(array $plugin): string
    {
        return $plugin['category'] !== null ? mb_strtolower($plugin['category']) : 'other';
    }

    /**
     * @param  array{installed: list<InstalledRow>, available: list<AvailableRow>}  $catalog
     * @return Collection<int, AvailableRow>
     */
    private function availableItems(array $catalog, string $search): Collection
    {
        $installedKeys = array_map(fn (array $plugin): string => $plugin['key'], $catalog['installed']);
        $available = collect($catalog['available'])
            ->reject(fn (array $plugin): bool => in_array($plugin['key'], $installedKeys, true))
            ->values();

        return $this->filterBySearch($available, fn (array $plugin): string => $plugin['name'] . ' ' . $plugin['description'], $search);
    }

    /**
     * @template TItem
     *
     * @param  Collection<int, TItem>  $items
     * @param  \Closure(TItem): string  $haystack
     * @return Collection<int, TItem>
     */
    private function filterBySearch(Collection $items, \Closure $haystack, string $search): Collection
    {
        if ($search === '') {
            return $items;
        }

        $needle = mb_strtolower($search);

        return $items->filter(fn ($item) => str_contains(mb_strtolower($haystack($item)), $needle))->values();
    }
}
