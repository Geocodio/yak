/**
 * The repositories that match a typed query, best match first. The name after the owner counts most, so "geocodio"
 * puts geocodio/geocodio before geocodio/api even though every slug starts with "geocodio/":
 *
 * 1. the name or the whole slug is the query
 * 2. the name starts with the query
 * 3. the slug starts with the query (the owner)
 * 4. a word of the name starts with the query (after `-`, `_` or `.`)
 * 5. the slug contains the query
 *
 * Within a tier the shorter name comes first, then the order the list had. An empty query keeps the list as it is.
 */
export function rankRepositories(slugs: string[], query: string): string[] {
    const needle = query.trim().toLowerCase();

    if (needle === '') {
        return slugs;
    }

    return slugs
        .map((slug, index) => {
            const lower = slug.toLowerCase();
            const name = lower.slice(lower.lastIndexOf('/') + 1);
            const tier =
                name === needle || lower === needle ? 0
                : name.startsWith(needle) ? 1
                : lower.startsWith(needle) ? 2
                : name.split(/[-_.]/).some((word) => word.startsWith(needle)) ? 3
                : lower.includes(needle) ? 4
                : null;

            return { slug, index, tier, length: name.length };
        })
        .filter((candidate): candidate is { slug: string; index: number; tier: number; length: number } => candidate.tier !== null)
        .sort((a, b) => a.tier - b.tier || a.length - b.length || a.index - b.index)
        .map((candidate) => candidate.slug);
}
