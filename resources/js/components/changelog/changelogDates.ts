type Dated = { releasedAt: string };
type Day = { features: Dated[]; fixes: Dated[] };

/** True when the entry came out after the person's last visit; nothing is new on a first visit. */
export function isNewSince(entry: Dated, lastSeenAt: string | null): boolean {
    return lastSeenAt !== null && Date.parse(entry.releasedAt) > Date.parse(lastSeenAt);
}

/** The day the "Your last visit" line sits above: the first one older than the visit, when a newer day comes before it. */
export function lastVisitIndex(days: Day[], lastSeenAt: string | null): number | null {
    if (lastSeenAt === null) {
        return null;
    }

    const index = days.findIndex((day) => {
        const entries = [...day.features, ...day.fixes];

        return entries.length > 0 && entries.every((entry) => !isNewSince(entry, lastSeenAt));
    });

    return index > 0 ? index : null;
}
