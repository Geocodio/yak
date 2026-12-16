export type Rect = { x: number; y: number; width: number; height: number };

/** Where the tab strip and the page go: a page in HTML fullscreen fills the window and the strip is hidden. */
export function decideFullscreenLayout(options: { content: { width: number; height: number }; isHtmlFullscreen: boolean; stripHeight: number }): {
    isStripVisible: boolean;
    page: Rect;
} {
    const { width, height } = options.content;
    if (options.isHtmlFullscreen) return { isStripVisible: false, page: { x: 0, y: 0, width, height } };
    return { isStripVisible: true, page: { x: 0, y: options.stripHeight, width, height: height - options.stripHeight } };
}
