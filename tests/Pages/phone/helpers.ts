import { expect, type Locator } from 'playwright/test';

/** The two phones of these tests: the common one, and the short one with a bar of tabs. */
export const phone = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } as const;
export const shortPhone = { viewport: { width: 375, height: 667 }, isMobile: true, hasTouch: true } as const;

/** Where an element is on the page. */
export async function boxOf(locator: Locator): Promise<{ x: number; y: number; width: number; height: number }> {
    const box = await locator.boundingBox();
    expect(box, 'the element has a box').not.toBeNull();

    return box as { x: number; y: number; width: number; height: number };
}

/** A finger needs 44 px. */
export async function expectTouchTarget(locator: Locator): Promise<void> {
    for (const element of await locator.all()) {
        const { width, height } = await boxOf(element);
        expect(height).toBeGreaterThanOrEqual(43.5);
        expect(width).toBeGreaterThanOrEqual(43.5);
    }
}

/** Whether the whole element is on the screen. */
export async function isOnScreen(locator: Locator): Promise<boolean> {
    const viewport = locator.page().viewportSize() as { width: number; height: number };
    const { x, y, width, height } = await boxOf(locator);

    return x >= -0.5 && y >= -0.5 && x + width <= viewport.width + 0.5 && y + height <= viewport.height + 0.5;
}
