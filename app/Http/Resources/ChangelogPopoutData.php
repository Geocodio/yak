<?php

namespace App\Http\Resources;

use App\DataTransferObjects\ChangelogEntry;
use Illuminate\Support\Collection;

/**
 * The "What's new" popout: the newest unseen feature and how many others came with it. Mirrors `ChangelogPopoutData`
 * in resources/js/types/changelog.ts.
 */
final class ChangelogPopoutData
{
    /**
     * @param  Collection<int, ChangelogEntry>  $unseenFeatures  newest first, not empty
     * @return array{title: string, lineHtml: string, imageUrl: string|null, link: array{href: string, label: string}|null, moreCount: int, releasedAt: string}
     */
    public static function from(Collection $unseenFeatures): array
    {
        $newest = $unseenFeatures->firstOrFail();

        return [
            'title' => $newest->title,
            'lineHtml' => $newest->bulletsHtml[0] ?? '',
            'imageUrl' => $newest->imageUrl(),
            'link' => ChangelogEntryData::from($newest)['link'],
            'moreCount' => $unseenFeatures->count() - 1,
            'releasedAt' => $newest->releasedAt->toIso8601String(),
        ];
    }
}
