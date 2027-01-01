<?php

namespace App\Http\Resources;

use App\DataTransferObjects\SandboxReference;
use App\Models\Thread;
use App\Models\User;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\SandboxCapacity;
use Illuminate\Support\Collection;

/**
 * Per person count of awake sandboxes, for admins. Counts the same slots the
 * person share limit counts: starting, running and paused sandboxes, each
 * shared container once, with sub-threads under the owner of their stack.
 * Counts only: no thread title or id leaves this class, so private threads stay private.
 */
final class AwakeShareData
{
    /**
     * @return list<array{name: string, awake: int, cap: int}>
     */
    public static function forAdmin(): array
    {
        return array_values(self::counts(app(SandboxCapacity::class)->awakeSlots()));
    }

    /**
     * Slot usage for the System page tiles, counts only. `servers` is there when the card groups by server: more than one
     * takes threads or holds an awake sandbox. `tiles` names the person of each used slot by the place in `people`.
     *
     * @return array{total: int, used: int, perPersonCap: int, people: list<array{name: string, initials: string, awake: int}>, servers?: list<array{name: string, places: int, used: int, takesThreads: bool, reviews: int, tiles: list<int>}>}
     */
    public static function slots(): array
    {
        $capacity = app(SandboxCapacity::class);
        $placement = app(SandboxPlacement::class);
        $slots = $capacity->awakeSlots();
        $rows = self::counts($slots);
        $people = array_map(fn (array $row): array => [
            'name' => $row['name'],
            'initials' => collect(preg_split('/\s+/', trim($row['name'])) ?: [])->filter()->take(2)->map(fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)))->implode(''),
            'awake' => $row['awake'],
        ], array_values($rows));
        $perPersonCap = (int) config('yak.threads.person_awake_cap');
        $taking = $placement->serversTakingThreads();
        $holding = $slots->map(fn (Thread $slot): string => $slot->sandboxServer())->all();
        $shown = array_values(array_filter(app(SandboxServers::class)->names(), fn (string $name): bool => in_array($name, $taking, true) || in_array($name, $holding, true)));

        if (count($shown) < 2) {
            return ['total' => $capacity->awakeCap(SandboxReference::LOCAL), 'used' => $capacity->awakeCount(), 'perPersonCap' => $perPersonCap, 'people' => $people];
        }

        $index = array_flip(array_keys($rows));
        $reviews = $placement->reviewCounts();
        $servers = [];

        foreach ($shown as $name) {
            $takesThreads = in_array($name, $taking, true);
            $used = $capacity->awakeCount($name);
            $owned = $slots->filter(fn (Thread $slot): bool => $slot->sandboxServer() === $name && isset($index[$slot->getAttribute('effective_owner_id')]));

            $servers[] = [
                'name' => $name,
                'places' => $takesThreads ? $capacity->awakeCap($name) : $used,
                'used' => $used,
                'takesThreads' => $takesThreads,
                'reviews' => $name === SandboxReference::LOCAL ? 0 : ($reviews[$name] ?? 0),
                'tiles' => array_values($owned->map(fn (Thread $slot): int => $index[$slot->getAttribute('effective_owner_id')])->sort()->all()),
            ];
        }

        return [
            'total' => array_sum(array_column($servers, 'places')),
            'used' => array_sum(array_column($servers, 'used')),
            'perPersonCap' => $perPersonCap,
            'people' => $people,
            'servers' => $servers,
        ];
    }

    /**
     * @param  Collection<int, Thread>  $slots
     * @return array<int|string, array{name: string, awake: int, cap: int}> keyed by user id, most first
     */
    private static function counts(Collection $slots): array
    {
        $cap = (int) config('yak.threads.person_awake_cap');
        $counts = $slots->whereNotNull('effective_owner_id')->countBy('effective_owner_id')->sortDesc();
        $names = User::query()->whereIn('id', $counts->keys())->pluck('name', 'id');

        return $counts
            ->map(fn (int $awake, int|string $userId): array => ['name' => (string) ($names[$userId] ?? 'Unknown'), 'awake' => $awake, 'cap' => $cap])
            ->all();
    }
}
