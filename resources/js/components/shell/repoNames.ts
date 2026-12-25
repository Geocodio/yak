const nameOf = (slug: string): string => slug.slice(slug.lastIndexOf('/') + 1);

/** How the list writes a repository: without its owner, unless the list also holds a repository of that name with another owner, such as a fork. */
export function repoNamer(slugs: string[]): (slug: string) => string {
    const slugsByName = new Map<string, Set<string>>();
    for (const slug of slugs) {
        const name = nameOf(slug).toLowerCase();
        slugsByName.set(name, (slugsByName.get(name) ?? new Set()).add(slug.toLowerCase()));
    }

    return (slug) => ((slugsByName.get(nameOf(slug).toLowerCase())?.size ?? 0) > 1 ? slug : nameOf(slug));
}
