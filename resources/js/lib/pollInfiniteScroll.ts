/**
 * Reload options for polling a page whose list is an infinite-scroll prop.
 * A poll fetches page 1 again; merging it with the `prepend` intent puts
 * page 1's rows first, in the server's order, ahead of the rows already
 * scrolled into, instead of appending a brand-new row after the last
 * loaded page. The server's `matchOn('data.id')` drops the stale copies.
 * The list must also keep `preserveUrl` on, so the URL, and with it the
 * page a poll fetches, stays on page 1 while the user scrolls.
 */
export function pollInfiniteScroll(only: string[]) {
    return { only, headers: { 'X-Inertia-Infinite-Scroll-Merge-Intent': 'prepend' } };
}

/** The most pages the server sends in one refresh, as `LoadedPages::MAX` says. */
const MAX_LOADED_PAGES = 10;

/**
 * Reload options for polling a list that is grouped. A row that changes group belongs somewhere else, and the page
 * cannot know where among the rows it read before. So the poll asks for all the pages on screen and replaces them.
 * With more pages than the server sends at once, the rows stay as they are and only `others` refresh; an empty `only`
 * would load the whole page again.
 */
export function refreshLoadedPages(list: string, rows: { data: unknown[]; per_page: number }, others: string[] = ['arrangement']) {
    const pages = Math.max(1, Math.ceil(rows.data.length / rows.per_page));

    return pages > MAX_LOADED_PAGES ? { only: others } : { only: [list, ...others], reset: [list], headers: { 'X-Yak-Loaded-Pages': String(pages) } };
}
