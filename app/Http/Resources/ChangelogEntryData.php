<?php

namespace App\Http\Resources;

use App\DataTransferObjects\ChangelogEntry;

/**
 * One changelog entry on the page. Mirrors `ChangelogEntryData` in resources/js/types/changelog.ts.
 */
final class ChangelogEntryData
{
    /**
     * @return array{slug: string, title: string, kind: 'feature'|'fix', icon: string|null, imageUrl: string|null, link: array{href: string, label: string}|null, bulletsHtml: list<string>, releasedAt: string}
     */
    public static function from(ChangelogEntry $entry): array
    {
        return [
            'slug' => $entry->slug,
            'title' => $entry->title,
            'kind' => $entry->kind->value,
            'icon' => $entry->icon,
            'imageUrl' => $entry->imageUrl(),
            'link' => $entry->link !== null && $entry->linkLabel !== null ? ['href' => $entry->link, 'label' => $entry->linkLabel] : null,
            'bulletsHtml' => $entry->bulletsHtml,
            'releasedAt' => $entry->releasedAt->toIso8601String(),
        ];
    }
}
