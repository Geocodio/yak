<?php

namespace App\Http\Resources;

use App\DataTransferObjects\ChangelogEntry;
use App\Enums\ChangelogKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * One day of the changelog page. Mirrors `ChangelogDayData` in resources/js/types/changelog.ts.
 */
final class ChangelogDayData
{
    /**
     * @param  Collection<int, ChangelogEntry>  $entries  the entries released on `$date`, newest first
     * @return array{date: string, label: string, detail: string, isToday: bool, features: list<array<string, mixed>>, fixes: list<array<string, mixed>>}
     */
    public static function from(CarbonImmutable $date, Collection $entries): array
    {
        $today = CarbonImmutable::today();
        $isToday = $date->isSameDay($today);
        $isYesterday = $date->isSameDay($today->subDay());
        $ofKind = fn (ChangelogKind $kind): array => $entries
            ->filter(fn (ChangelogEntry $entry): bool => $entry->kind === $kind)
            ->map(fn (ChangelogEntry $entry): array => ChangelogEntryData::from($entry))
            ->values()
            ->all();

        return [
            'date' => $date->toDateString(),
            'label' => $isToday ? 'Today' : ($isYesterday ? 'Yesterday' : $date->format('l')),
            'detail' => $isToday || $isYesterday ? $date->format('l, j M') : $date->format('j M'),
            'isToday' => $isToday,
            'features' => $ofKind(ChangelogKind::Feature),
            'fixes' => $ofKind(ChangelogKind::Fix),
        ];
    }
}
