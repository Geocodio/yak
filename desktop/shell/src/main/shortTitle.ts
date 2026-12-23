/** A page's title without the " · Yak" every page puts on it; empty when nothing is left. */
export function shortTitle(title: string): string {
    return title.replace(/\s*[-\u00b7\u2013\u2014]\s*Yak$/, '').trim();
}
