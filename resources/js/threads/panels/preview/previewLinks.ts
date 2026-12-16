const PREVIEW_HREF = /<a href="preview:(\/[^"]*)"/g;

/** The page paths a reply links with `preview:/path`, in order, each once. */
export function previewPaths(html: string): string[] {
    return [...new Set([...html.matchAll(PREVIEW_HREF)].map((match) => decodeEntities(match[1])))];
}

function decodeEntities(path: string): string {
    return path.replace(/&amp;/g, '&').replace(/&quot;/g, '"').replace(/&#0*39;/g, "'");
}
