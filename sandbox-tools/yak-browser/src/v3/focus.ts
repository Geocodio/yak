import type { Page } from 'playwright-core';
import { idle, requireVisible, type ActionContext } from './actions.ts';
import type { Rect } from './types.ts';

/** How long the focus must stay in one place before the cut may hold on it. */
const STILL_MS = 400;
const STILL_TIMEOUT_MS = 5_000;
const POLL_MS = 50;
/** Time for the scroll to play at full speed before the wait after it is sped up. */
const SCROLL_MS = 700;
/** Movement the highlight's padding hides. */
const TOLERANCE_PX = 4;

/** The part of `selector` a viewer can see, cut to the viewport and every scroll area around it, and how much of the element that is. */
async function visiblePart(page: Page, selector: string): Promise<{ rect: Rect | null; ratio: number }> {
  return page.locator(selector).first().evaluate(
    (element) =>
      new Promise<{ rect: Rect | null; ratio: number }>((resolve) => {
        const observer = new IntersectionObserver(([entry]) => {
          observer.disconnect();
          const { x, y, width: w, height: h } = entry.intersectionRect;
          const shows = w >= 1 && h >= 1 && element.checkVisibility({ opacityProperty: true, visibilityProperty: true });
          resolve(shows ? { rect: { x, y, w, h }, ratio: entry.intersectionRatio } : { rect: null, ratio: 0 });
        });
        observer.observe(element);
      }),
    undefined,
    { timeout: 1_000 },
  ).catch(() => ({ rect: null, ratio: 0 }));
}

function samePlace(a: Rect, b: Rect): boolean {
  return (['x', 'y', 'w', 'h'] as const).every((side) => Math.abs(a[side] - b[side]) <= TOLERANCE_PX);
}

/**
 * Wait until the focus is on screen and stays in one place. Returns where it is and a
 * moment (wall-clock ms) in the middle of that calm stretch, so the frame the cut holds
 * there shows the element under its highlight.
 */
export async function holdFocus(page: Page, selector: string): Promise<{ rect: Rect; at: number }> {
  const deadline = Date.now() + STILL_TIMEOUT_MS;
  let rect: Rect | null = null;
  let since = 0;
  for (;;) {
    const next = (await visiblePart(page, selector)).rect;
    const now = Date.now();
    if (rect === null || next === null || !samePlace(rect, next)) {
      rect = next;
      since = now;
    } else if (now - since >= STILL_MS) {
      return { rect, at: since + STILL_MS / 2 };
    }
    if (now > deadline) {
      throw new Error(rect === null ? `focus is not on screen when the shot ends: ${selector}` : `focus keeps moving or changing size: ${selector}`);
    }
    await new Promise((resolve) => setTimeout(resolve, POLL_MS));
  }
}

/** Scroll the focus into view, inside its own scroll areas too, when part of it is cut off. Returns the part that shows. */
export async function bringOnScreen(page: Page, selector: string, ctx?: ActionContext): Promise<Rect> {
  await idle(ctx, requireVisible(page, selector));
  const { rect, ratio } = await visiblePart(page, selector);
  if (rect !== null && ratio === 1) return rect;
  await page.locator(selector).first().evaluate(
    (element, isOffScreen) => {
      // A focus too tall for a scroll area shows its top there, or moves only as far as it must. That area is then what the window has to show.
      let target = element;
      for (let area = element.parentElement; area !== null && area !== document.body; area = area.parentElement) {
        const inner = target.getBoundingClientRect();
        const outer = area.getBoundingClientRect();
        if (getComputedStyle(area).overflowY === 'visible' || inner.height <= outer.height) continue;
        const top = inner.top - outer.top - area.clientTop;
        const bottom = top + inner.height - area.clientHeight;
        const left = inner.left - outer.left - area.clientLeft;
        const right = left + inner.width - area.clientWidth;
        area.scrollBy({
          behavior: 'smooth',
          top: isOffScreen || top > 0 ? top : Math.min(0, bottom),
          left: Math.min(left, Math.max(0, right)),
        });
        target = area;
      }
      // The middle of the window is clear of sticky headers and footers.
      const fits = target.getBoundingClientRect().height <= window.innerHeight;
      target.scrollIntoView({ behavior: 'smooth', block: fits ? 'center' : isOffScreen ? 'start' : 'nearest' });
    },
    ratio === 0,
  );
  await new Promise((resolve) => setTimeout(resolve, SCROLL_MS));
  return (await idle(ctx, holdFocus(page, selector))).rect;
}
