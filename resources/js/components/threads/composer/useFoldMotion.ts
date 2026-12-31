import { useEffect, useLayoutEffect, useRef, type RefObject } from 'react';
import { EASE_OUT_QUART, isMotionReduced } from '@/components/threads/holds/HeldStepCard';

/**
 * Moves the message box between its slim and its full height. It starts at the height on the screen, so a box that is
 * still moving turns around where it is. Reduce Motion swaps at once.
 */
export function useFoldMotion(box: RefObject<HTMLElement | null>, isCollapsed: boolean, isEnabled: boolean): void {
    const shownHeight = useRef(0);
    const motion = useRef<Animation | null>(null);

    useLayoutEffect(() => {
        const node = box.current;
        const from = shownHeight.current;
        motion.current?.cancel();

        if (node === null || !isEnabled || from === 0 || isMotionReduced()) {
            return;
        }

        const to = node.offsetHeight;

        if (from !== to) {
            // The clip hides what has no room yet, and leaves the chips above the box and its shadow in sight.
            const clipPath = 'inset(-100px -8px -3px -8px)';
            motion.current = node.animate([{ height: `${from}px`, clipPath }, { height: `${to}px`, clipPath }], { duration: 220, easing: EASE_OUT_QUART });
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- only a fold or an unfold moves the box
    }, [isCollapsed]);

    useEffect(() => {
        const node = box.current;

        if (node === null) {
            return;
        }

        const observer = new ResizeObserver(() => { shownHeight.current = node.offsetHeight; });
        observer.observe(node);

        return () => observer.disconnect();
    }, [box]);
}
