<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * How a person arranged a list page: up to two levels of groups, and the columns they hid. It is kept on their
 * account, so the page looks the same on every device.
 *
 * @phpstan-type Arrangement array{group: ?string, subgroup: ?string, hidden: list<string>}
 */
final class ListArrangement
{
    /** @var array<string, list<string>> What each list can be grouped by. */
    public const array GROUPINGS = [
        'thread-log' => ['status', 'day', 'repo', 'source', 'starter'],
        'pr-reviews' => ['pull_request', 'severity', 'category', 'repo'],
        'deployments' => ['repo', 'status'],
        'repositories' => ['status', 'setup', 'review', 'ci'],
    ];

    /** @var array<string, list<string>> The columns that can be hidden; the first column of a table always shows. */
    public const array COLUMNS = [
        'thread-log' => ['source', 'starter', 'repo', 'pull_request', 'cost', 'last_activity'],
        'pr-reviews' => ['file', 'severity', 'category', 'reactions'],
        'deployments' => ['repo', 'status', 'last_accessed', 'url'],
        'repositories' => ['access', 'ci', 'setup', 'base', 'status', 'default', 'tasks_total', 'tasks_7d', 'review', 'approval'],
    ];

    /**
     * The person's arrangement of the list. Null in the phone app's web view, which cannot change one.
     *
     * @return Arrangement|null
     */
    public static function for(?User $user, string $list): ?array
    {
        if ($user === null || Auth::getDefaultDriver() === 'app-embed') {
            return null;
        }

        return self::clean($list, (array) ($user->list_arrangements[$list] ?? []));
    }

    /**
     * Stores the arrangement of one list and keeps the others. The row is read again under a lock, as two changes made
     * right after each other arrive at the same time.
     *
     * @param  array<string, mixed>  $arrangement
     * @param  bool  $isPatch  keep what is stored for this list, apart from the given keys
     */
    public static function save(User $user, string $list, array $arrangement, bool $isPatch = false): void
    {
        DB::transaction(function () use ($user, $list, $arrangement, $isPatch): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $stored = $locked->list_arrangements ?? [];
            $locked->forceFill(['list_arrangements' => [...$stored, $list => [...($isPatch ? ($stored[$list] ?? []) : []), ...$arrangement]]])->save();
            // The rest of this request reads what is stored now.
            $user->forceFill(['list_arrangements' => $locked->list_arrangements])->syncOriginalAttribute('list_arrangements');
        });
    }

    /**
     * Only values this release knows, so an arrangement another release stored still opens the page.
     *
     * @param  array<array-key, mixed>  $stored
     * @return Arrangement
     */
    private static function clean(string $list, array $stored): array
    {
        $known = fn (mixed $value): ?string => is_string($value) && in_array($value, self::GROUPINGS[$list], true) ? $value : null;
        $group = $known($stored['group'] ?? null);
        $subgroup = $known($stored['subgroup'] ?? null);

        return [
            'group' => $group,
            'subgroup' => $group === null || $subgroup === $group ? null : $subgroup,
            'hidden' => array_values(array_intersect(self::COLUMNS[$list], (array) ($stored['hidden'] ?? []))),
        ];
    }

    /**
     * The levels to sort by, in order.
     *
     * @param  Arrangement|null  $arrangement
     * @return list<string>
     */
    public static function levels(?array $arrangement): array
    {
        return array_values(array_filter([$arrangement['group'] ?? null, $arrangement['subgroup'] ?? null]));
    }
}
