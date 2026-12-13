/** Widths, in pixels, where the thread page changes how many columns sit side by side. */
export const DESKTOP_MIN = 1024;
export const RAIL_MIN = 1200;
export const LIST_BESIDE_PANEL_MIN = 1440;
export const RAIL_BESIDE_PANEL_MIN = 1680;

export type PanelLayout = { list: boolean; rail: boolean; panel: boolean };

/**
 * Which columns sit beside the conversation. With no panel open the list follows the person's choice and the right rail
 * stays from 1200 px. An open panel needs room: the right rail folds first, below 1680 px, then the list, below 1440 px. A folded column
 * stays reachable over the page.
 */
export function panelLayout(width: number, { isListOpen, isPanelOpen }: { isListOpen: boolean; isPanelOpen: boolean }): PanelLayout {
    const isDesktop = width >= DESKTOP_MIN;

    if (!isPanelOpen) {
        return { list: isDesktop && isListOpen, rail: width >= RAIL_MIN, panel: false };
    }

    return { list: isDesktop && isListOpen && width >= LIST_BESIDE_PANEL_MIN, rail: width >= RAIL_BESIDE_PANEL_MIN, panel: true };
}
