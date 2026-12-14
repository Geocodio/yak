const OLD_FRAGMENTS: Record<string, string> = { questions: 'card-question', 'co-owner': 'card-co-owner' };

/** The element id an address fragment points at; the names old task links used map to the thread's own ids. */
export function resolveFragment(fragment: string, turnAnchors: Record<string, string>): string {
    if (fragment.startsWith('turn-')) {
        return turnAnchors[fragment.slice('turn-'.length)] ?? fragment;
    }

    return OLD_FRAGMENTS[fragment] ?? fragment;
}
