/** Where the rows and the group titles stand in the page, by the key in their `data-list-part`, top to bottom. */
export type ListPlaces = Map<string, { element: HTMLElement; box: DOMRect }>;

const PART = '[data-list-part]';
const GHOST = 'data-list-ghost';

/** The row that leaves its place fades out, then everything else slides as one, then the row fades in where it now belongs. */
const LEAVE = { id: 'list-leave', duration: 90, easing: 'ease-out', fill: 'forwards' } as const;
const SLIDE = { id: 'list-slide', duration: 220, easing: 'cubic-bezier(0.165, 0.84, 0.44, 1)', fill: 'backwards' } as const;
const ARRIVE = { id: 'list-arrive', duration: 160, easing: 'ease-out', fill: 'backwards' } as const;
const TINT = { id: 'list-tint', duration: 900, easing: 'ease-out', fill: 'backwards' } as const;
/** A row that was there all along, in a group that the person opens. */
const UNFOLD = { ...ARRIVE, id: 'list-unfold' } as const;
/** How long the rows have been sliding when the way is free for the row that comes in. A group that opens makes room for all its rows at once. */
const WAY_IS_FREE_AFTER = 150;
const GROUP_IS_FREE_AFTER = 60;

const isTitle = (part: string): boolean => part.startsWith('title:');

/**
 * The parts that keep their order from `before` to `after`: they can slide at the same time without one crossing
 * another. As many as possible do, and the titles always, because the eye holds on to them.
 */
export function partsThatSlide(before: string[], after: string[]): Set<string> {
    const rank = new Map(before.map((part, index) => [part, index]));
    const both = after.filter((part) => rank.has(part));
    // The best chain that ends at each part, and the part before it in that chain.
    const weights: number[] = [];
    const previous: number[] = [];

    both.forEach((part, at) => {
        let best = -1;
        for (let other = 0; other < at; other++) {
            if (rank.get(both[other])! < rank.get(part)! && (best === -1 || weights[other] > weights[best])) {
                best = other;
            }
        }
        previous[at] = best;
        weights[at] = (isTitle(part) ? both.length : 1) + (best === -1 ? 0 : weights[best]);
    });

    const sliding = new Set<string>();
    for (let at = weights.indexOf(Math.max(...weights)); at >= 0; at = previous[at]) {
        sliding.add(both[at]);
    }

    return sliding;
}

function placesIn(list: HTMLElement): ListPlaces {
    return new Map([...list.querySelectorAll<HTMLElement>(PART)].map((element) => [element.dataset.listPart ?? '', { element, box: element.getBoundingClientRect() }]));
}

/** Where everything stands before the list changes. Null when the change should show at once: with reduced motion, or in a hidden tab. */
export function placesBefore(list: HTMLElement | null): ListPlaces | null {
    if (list === null || document.visibilityState !== 'visible' || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return null;
    }

    // A motion that still runs ends first, so each part is at the place it was on its way to.
    list.getAnimations({ subtree: true }).filter(({ id }) => id.startsWith('list-')).forEach((animation) => animation.finish());
    list.querySelectorAll(`[${GHOST}]`).forEach((ghost) => ghost.remove());

    return placesIn(list);
}

function fadeOutInPlace(list: HTMLElement, { element, box }: { element: HTMLElement; box: DOMRect }): void {
    // React took the old row out of the page, so that very element can fade. A row it moved is still in use.
    const ghost = element.isConnected ? (element.cloneNode(true) as HTMLElement) : element;
    const view = list.getBoundingClientRect();

    for (const node of [ghost, ...ghost.querySelectorAll<HTMLElement>('[data-testid], [data-thread-row]')]) {
        delete node.dataset.testid;
        delete node.dataset.threadRow;
        delete node.dataset.listPart;
    }
    ghost.setAttribute(GHOST, '');
    ghost.setAttribute('aria-hidden', 'true');
    ghost.inert = true;
    Object.assign(ghost.style, { position: 'absolute', margin: '0', pointerEvents: 'none', top: `${box.top - view.top + list.scrollTop}px`, left: `${box.left - view.left}px`, width: `${box.width}px`, height: `${box.height}px` });
    list.append(ghost);
    ghost.animate([{ opacity: 1 }, { opacity: 0 }], LEAVE).onfinish = () => ghost.remove();
}

/** Moves the list from the places it had to the ones it has now, as one: nothing passes over anything else. `isFold`: the person folded a group, so its rows are not news and get no tint. */
export function playListMotion(list: HTMLElement, before: ListPlaces, isFold = false): void {
    const after = placesIn(list);
    const sliding = partsThatSlide([...before.keys()], [...after.keys()]);
    const view = list.getBoundingClientRect();
    const isInView = ({ top, bottom }: DOMRect) => bottom > view.top && top < view.bottom;
    // A row that already folded away has no height, and needs no goodbye.
    const leaving = [...before].filter(([part, { box }]) => !sliding.has(part) && box.height > 0 && isInView(box));
    const wayIsFreeAfter = isFold ? GROUP_IS_FREE_AFTER : WAY_IS_FREE_AFTER;
    const startsAfter = leaving.length > 0 ? LEAVE.duration : 0;

    leaving.forEach(([, place]) => fadeOutInPlace(list, place));
    after.forEach(({ element, box }, part) => {
        const old = before.get(part);

        if (old !== undefined && sliding.has(part)) {
            const distance = old.box.top - box.top;
            if (Math.abs(distance) > 0.5 && (isInView(old.box) || isInView(box))) {
                element.animate([{ transform: `translateY(${distance}px)` }, { transform: 'none' }], { ...SLIDE, delay: startsAfter });
            }
        } else if (isInView(box)) {
            element.animate([{ opacity: 0 }, { opacity: 1 }], { ...(isFold ? UNFOLD : ARRIVE), delay: startsAfter + wayIsFreeAfter });
            if (!isTitle(part) && !isFold) {
                element.animate([{ backgroundColor: 'var(--accent-soft)' }, { backgroundColor: 'transparent' }], { ...TINT, delay: startsAfter + wayIsFreeAfter });
            }
        }
    });
}
