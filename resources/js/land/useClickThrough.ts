import { useEffect, useRef, type RefObject } from 'react';

type ClickThrough = {
    /** A mouse counts when it goes down, and a finger when it goes up, because it may have come to scroll. */
    onHit: (event: PointerEvent) => void;
    onNear?: (event: PointerEvent) => void;
    cursor?: string;
};

/**
 * Presses on the element, which has `data-near` while the pointer is on it. The land takes no clicks itself: the page scrolls over it. So a press counts
 * when it lands on the empty page around the content, never on something that stands over the land.
 */
export function useClickThrough(ref: RefObject<Element | null>, options: ClickThrough): void {
    const latest = useRef(options);
    latest.current = options;

    useEffect(() => {
        const pageOf = () => ref.current?.closest<HTMLElement>('.land')?.parentElement;
        const isOn = ({ target, clientX, clientY }: MouseEvent): boolean => {
            const box = ref.current?.getBoundingClientRect();
            if (box === undefined || !(target instanceof Element) || pageOf()?.contains(target) !== true || target.closest('[data-over-land] > *') !== null) {
                return false;
            }

            return clientX >= box.left && clientX <= box.right && clientY >= box.top && clientY <= box.bottom;
        };
        let isTouch = false;
        const onDown = (event: PointerEvent) => {
            isTouch = event.pointerType === 'touch';
            if (!isTouch && event.button === 0 && isOn(event)) {
                latest.current.onHit(event);
            }
        };
        const onClick = (event: PointerEvent) => isTouch && isOn(event) && latest.current.onHit(event);
        let isNear = false;
        // The yak and the yeti share the cursor of the page, so only the one that the pointer leaves clears it.
        const setNear = (next: boolean) => {
            const page = pageOf();
            if (page == null || (!next && !isNear)) {
                return;
            }
            if (next !== isNear) {
                isNear = next;
                ref.current?.toggleAttribute('data-near', next);
            }
            page.style.cursor = next ? (latest.current.cursor ?? 'pointer') : '';
        };
        const onMove = (event: PointerEvent) => {
            setNear(event.pointerType !== 'touch' && isOn(event));
            if (isNear) {
                latest.current.onNear?.(event);
            }
        };
        document.addEventListener('pointerdown', onDown);
        document.addEventListener('click', onClick);
        document.addEventListener('pointermove', onMove, { passive: true });

        return () => {
            setNear(false);
            document.removeEventListener('pointerdown', onDown);
            document.removeEventListener('click', onClick);
            document.removeEventListener('pointermove', onMove);
        };
    }, [ref]);
}
