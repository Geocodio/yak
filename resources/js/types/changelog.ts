/** Mirrors ChangelogEntryData in app/Http/Resources/ChangelogEntryData.php. */
export type ChangelogEntryData = {
    slug: string;
    title: string;
    kind: 'feature' | 'fix';
    icon: string | null;
    imageUrl: string | null;
    bulletsHtml: string[];
    releasedAt: string;
};

/** Mirrors ChangelogDayData in app/Http/Resources/ChangelogDayData.php. */
export type ChangelogDayData = {
    date: string;
    label: string;
    detail: string;
    isToday: boolean;
    features: ChangelogEntryData[];
    fixes: ChangelogEntryData[];
};

export type ChangelogPageData = {
    days: ChangelogDayData[];
    lastSeenAt: string | null;
    earlierUrl: string | null;
};
