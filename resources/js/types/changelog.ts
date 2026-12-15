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

/** Mirrors ChangelogPopoutData in app/Http/Resources/ChangelogPopoutData.php. */
export type ChangelogPopoutData = {
    title: string;
    lineHtml: string;
    imageUrl: string | null;
    moreCount: number;
    releasedAt: string;
};
